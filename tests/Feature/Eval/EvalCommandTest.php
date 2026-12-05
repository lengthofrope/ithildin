<?php

use App\Eval\EvalFixtureLoader;
use App\Extraction\EmbedEntityNames;
use App\Eval\RecallAtK;
use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ModelRole;
use App\Models\EvalAnswer;
use App\Models\EvalRun;
use App\Models\ModelRoleDefault;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use App\Notes\EmbedNote;
use App\Notes\NoteOrigin;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Storage::fake('local');
    Queue::fake([EmbedNote::class, EmbedEntityNames::class]);
    config()->set('ithildin.retrieval.top_k', 5);
    config()->set('ithildin.retrieval.min_similarity', 0.1);
    $this->owner = User::factory()->globalAdmin()->create();
});

/**
 * Decode the eval questions the command asks.
 *
 * @return list<array<string, mixed>>
 */
function evalQuestions(): array
{
    return json_decode(file_get_contents(base_path('evals/questions.json')), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Script one plain, uncited reply per eval question, enough for every question that retrieves notes.
 */
function scriptEvalReplies(): void
{
    test()->fakeModels()->replyWith(...array_fill(0, count(evalQuestions()), json_encode(['answer' => 'Not in the notes.', 'cited_note_ids' => []])));
}

/**
 * The provider model that is the default for a role.
 */
function defaultModelId(ModelRole $role): int
{
    return ModelRoleDefault::where('role', $role)->sole()->provider_model_id;
}

it('stores a run in the Eval realm with its models, k, threshold and an answer per question', function () {
    scriptEvalReplies();

    $this->artisan('ithildin:eval', ['--rag' => true])->assertSuccessful();

    $run = EvalRun::sole();
    $realm = Realm::where('name', EvalFixtureLoader::REALM_NAME)->sole();
    expect($run->realm_id)->toBe($realm->id)
        ->and($run->embedding_model_id)->toBe(defaultModelId(ModelRole::Embeddings))
        ->and($run->query_model_id)->toBe(defaultModelId(ModelRole::Query))
        ->and($run->k)->toBe(5)
        ->and($run->min_similarity)->toBe(0.1)
        ->and($run->started_at)->not->toBeNull()
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->answers()->orderBy('question_id')->pluck('question_id')->all())->toBe(array_column(evalQuestions(), 'id'))
        ->and($run->answers()->where('realm_id', '!=', $realm->id)->exists())->toBeFalse();

    foreach (evalQuestions() as $question) {
        $answer = $run->answers()->where('question_id', $question['id'])->sole();
        expect($answer->question_type)->toBe($question['type'])
            ->and($answer->answer)->not->toBeNull()
            ->and($answer->judgement)->toBeNull();
    }
});

it('stores the retrieved and cited ids per answer and the recall@k of the retrieved ids', function () {
    config()->set('ithildin.retrieval.min_similarity', -1.0);
    $fixtureIds = array_column(json_decode(file_get_contents(base_path(EvalFixtureLoader::DEFAULT_PATH)), true), 'id');
    $citesFirstFixture = json_encode(['answer' => 'From the notes.', 'cited_note_ids' => [$fixtureIds[0], 'not-a-retrieved-id']]);
    $this->fakeModels()->replyWith(...array_fill(0, count(evalQuestions()), $citesFirstFixture));

    $this->artisan('ithildin:eval', ['--rag' => true])->assertSuccessful();

    $recall = new RecallAtK(5);
    foreach (evalQuestions() as $question) {
        $answer = EvalAnswer::where('question_id', $question['id'])->sole();
        expect($answer->retrieved_note_ids)->toHaveCount(5)
            ->and($answer->cited_note_ids)->toBe(in_array($fixtureIds[0], $answer->retrieved_note_ids, true) ? [$fixtureIds[0]] : [])
            ->and($answer->recall === null)->toBe($question['expected_note_ids'] === []);

        if ($answer->recall !== null) {
            expect($answer->recall)->toEqualWithDelta($recall->forQuestion($question['expected_note_ids'], $answer->retrieved_note_ids), 1e-9);
        }
    }

    expect(EvalAnswer::whereNotNull('recall')->where('recall', '>', 0)->exists())->toBeTrue('no question found any expected note')
        ->and(EvalAnswer::where('question_type', 'discovery')->whereNotNull('recall')->exists())->toBeFalse();
});

it('makes the first run the baseline and stores a second run separately, without a baseline flag and with its own answers', function () {
    scriptEvalReplies();
    $this->artisan('ithildin:eval', ['--rag' => true])->assertSuccessful();
    scriptEvalReplies();

    $this->artisan('ithildin:eval', ['--rag' => true])->assertSuccessful();

    [$first, $second] = EvalRun::orderBy('id')->get()->all();
    expect($first->is_baseline)->toBeTrue()
        ->and($second->is_baseline)->toBeFalse()
        ->and($second->realm_id)->toBe($first->realm_id)
        ->and($second->answers()->count())->toBe(count(evalQuestions()))
        ->and($first->answers()->count())->toBe(count(evalQuestions()))
        ->and(Realm::where('name', EvalFixtureLoader::REALM_NAME)->count())->toBe(1);
});

it('marks a later run as the only baseline with --baseline', function () {
    scriptEvalReplies();
    $this->artisan('ithildin:eval', ['--rag' => true])->assertSuccessful();
    scriptEvalReplies();

    $this->artisan('ithildin:eval', ['--baseline' => true, '--rag' => true])->assertSuccessful();

    [$first, $second] = EvalRun::orderBy('id')->get()->all();
    expect($first->is_baseline)->toBeFalse()
        ->and($second->is_baseline)->toBeTrue();
});

it('leaves a run with failing embeddings unflagged when there is no baseline and makes the next clean run the baseline', function () {
    $this->fakeModels()->failEmbeddingsWith(new ModelTimeout('Embeddings model timed out.'));
    $this->artisan('ithildin:eval', ['--rag' => true])->assertFailed();
    $this->fakeModels()->failEmbeddingsWith(null);
    scriptEvalReplies();

    $this->artisan('ithildin:eval', ['--rag' => true])->assertSuccessful();

    [$failed, $clean] = EvalRun::orderBy('id')->get()->all();
    expect($failed->finished_at)->not->toBeNull()
        ->and($failed->is_baseline)->toBeFalse()
        ->and($clean->is_baseline)->toBeTrue();
});

it('leaves a run unflagged when a fixture note stays unembedded even though every answer succeeded', function () {
    $this->fakeModels()->failEmbeddingsWith(new ModelTimeout('Embeddings model timed out.'), EmbeddingPurpose::Document);
    scriptEvalReplies();

    $this->artisan('ithildin:eval', ['--rag' => true])->assertFailed();

    $run = EvalRun::sole();
    expect($run->answers()->whereNotNull('error')->exists())->toBeFalse()
        ->and($run->is_baseline)->toBeFalse();
});

it('leaves a run unflagged when one answer could not be given', function () {
    config()->set('ithildin.retrieval.min_similarity', -1.0);
    $usable = json_encode(['answer' => 'Not in the notes.', 'cited_note_ids' => []]);
    $this->fakeModels()->replyWith('{"answer": "", "cited_note_ids": []}', ...array_fill(0, count(evalQuestions()) - 1, $usable));

    $this->artisan('ithildin:eval', ['--rag' => true])->assertFailed();

    $run = EvalRun::sole();
    expect($run->answers()->whereNotNull('error')->count())->toBe(1)
        ->and($run->is_baseline)->toBeFalse();
});

it('still makes a run with errors the baseline with --baseline', function () {
    config()->set('ithildin.retrieval.min_similarity', -1.0);
    $this->fakeModels()->failWith(new ModelTimeout('Query model timed out.'));

    $this->artisan('ithildin:eval', ['--baseline' => true, '--rag' => true])->assertFailed();

    expect(EvalRun::sole()->is_baseline)->toBeTrue();
});

it('embeds every fixture note on the first run and none again on the next', function () {
    scriptEvalReplies();
    $this->artisan('ithildin:eval', ['--rag' => true])->assertSuccessful();
    $documentRequests = fn (): int => count(array_filter($this->fakeModels()->embedRequests(), fn (array $request): bool => $request['purpose'] === EmbeddingPurpose::Document));
    $afterFirst = $documentRequests();
    scriptEvalReplies();

    $this->artisan('ithildin:eval', ['--rag' => true])->assertSuccessful();

    $realm = Realm::where('name', EvalFixtureLoader::REALM_NAME)->sole();
    expect($afterFirst)->toBe(Note::where('realm_id', $realm->id)->count())
        ->and($documentRequests())->toBe($afterFirst);
});

it('prints k, the threshold, both models and the stored recall@k per type with n/a for types without expected notes', function () {
    scriptEvalReplies();

    expect(Artisan::call('ithildin:eval', ['--rag' => true]))->toBe(0);

    $output = Artisan::output();
    $run = EvalRun::sole();
    expect($output)->toContain("Run {$run->id} (baseline)", 'k 5', 'min similarity 0.1', "Embeddings: {$run->embeddingModel->provider->name} / {$run->embeddingModel->name}", "Query: {$run->queryModel->provider->name} / {$run->queryModel->name}");

    $perType = (new RecallAtK(5))->averagePerType($run->answers()->orderBy('question_id')->get()->map(fn (EvalAnswer $answer): array => ['type' => $answer->question_type, 'recall' => $answer->recall]));
    expect($perType)->toHaveCount(8);
    foreach ($perType as $type => $recall) {
        $shown = $recall === null ? 'n/a' : number_format($recall, 2);
        expect($output)->toMatch('/\|\s*'.preg_quote($type, '/').'\s*\|\s*'.preg_quote($shown, '/').'\s*\|/');
    }
    expect($output)->toMatch('/\|\s*discovery\s*\|\s*n\/a\s*\|/');
});

it('stores an answer the query model could not give with its error, the notes it was sent and their recall@k, keeps the run and exits non-zero', function () {
    config()->set('ithildin.retrieval.min_similarity', -1.0);
    $this->fakeModels()->failWith(new ModelTimeout('Query model timed out.'));

    $this->artisan('ithildin:eval', ['--rag' => true])
        ->expectsOutputToContain('could not be answered')
        ->assertFailed();

    $run = EvalRun::sole();
    expect($run->finished_at)->not->toBeNull()
        ->and($run->answers()->count())->toBe(count(evalQuestions()));
    $recall = new RecallAtK(5);
    foreach (evalQuestions() as $question) {
        $answer = $run->answers()->where('question_id', $question['id'])->sole();
        expect($answer->answer)->toBeNull()
            ->and($answer->error)->toContain('Query model timed out.')
            ->and($answer->retrieved_note_ids)->toHaveCount(5)
            ->and($answer->cited_note_ids)->toBe([]);

        if ($question['expected_note_ids'] !== []) {
            expect($answer->recall)->toEqualWithDelta($recall->forQuestion($question['expected_note_ids'], $answer->retrieved_note_ids), 1e-9);
        }
    }

    expect(EvalAnswer::where('recall', '>', 0)->exists())->toBeTrue('no failed chat call kept a recall above zero');
});

it('stores the notes sent to the query model and their recall@k when it replies with a blank answer', function () {
    config()->set('ithildin.retrieval.min_similarity', -1.0);
    $this->fakeModels()->replyWith(...array_fill(0, count(evalQuestions()), '{"answer": "", "cited_note_ids": []}'));

    $this->artisan('ithildin:eval', ['--rag' => true])->assertFailed();

    $recall = new RecallAtK(5);
    foreach (evalQuestions() as $question) {
        $answer = EvalAnswer::where('question_id', $question['id'])->sole();
        expect($answer->answer)->toBeNull()
            ->and($answer->error)->toContain('did not reply with a usable answer')
            ->and($answer->retrieved_note_ids)->toHaveCount(5)
            ->and($answer->cited_note_ids)->toBe([]);

        if ($question['expected_note_ids'] !== []) {
            expect($answer->recall)->toEqualWithDelta($recall->forQuestion($question['expected_note_ids'], $answer->retrieved_note_ids), 1e-9);
        }
    }

    expect(EvalAnswer::where('recall', '>', 0)->exists())->toBeTrue('no blank answer kept a recall above zero');
});

it('fails without touching anything when there is no global admin', function () {
    $this->owner->forceFill(['is_global_admin' => false])->save();

    $this->artisan('ithildin:eval', ['--rag' => true])
        ->expectsOutputToContain('global admin')
        ->assertFailed();

    expect(EvalRun::count())->toBe(0)
        ->and(Realm::where('name', EvalFixtureLoader::REALM_NAME)->exists())->toBeFalse();
});

it('fails with the message on one line, embeds nothing and stores no run when no query model is enabled', function () {
    ModelRoleDefault::where('role', ModelRole::Query)->delete();

    $this->artisan('ithildin:eval', ['--rag' => true])
        ->expectsOutput('No enabled model is configured for the query role.')
        ->assertFailed();

    expect(EvalRun::count())->toBe(0)
        ->and($this->fakeModels()->embedRequests())->toBe([]);
});

it('fails with the message on one line and stores no run when the Eval realm holds a note that is not in the fixture', function () {
    $realm = Realm::factory()->create(['name' => EvalFixtureLoader::REALM_NAME]);
    $foreign = Note::factory()->create(['realm_id' => $realm->id]);

    $this->artisan('ithildin:eval', ['--rag' => true])
        ->expectsOutputToContain($foreign->id)
        ->assertFailed();

    expect(EvalRun::count())->toBe(0);
});

it('fails and names the fixture notes that could not be embedded', function () {
    $this->fakeModels()->failEmbeddingsWith(new ModelTimeout('Embeddings model timed out.'));

    $this->artisan('ithildin:eval', ['--rag' => true])
        ->expectsOutputToContain('fixture notes could not be embedded')
        ->assertFailed();
});

it('removes the unfinished run when a question fails with an unexpected error', function () {
    config()->set('ithildin.retrieval.min_similarity', -1.0);
    $this->fakeModels()->failWith(new RuntimeException('Graph went away.'));

    expect(fn () => Artisan::call('ithildin:eval', ['--rag' => true]))->toThrow(RuntimeException::class, 'Graph went away.')
        ->and(EvalRun::count())->toBe(0)
        ->and(EvalAnswer::count())->toBe(0);
});

/**
 * The number of nodes in the realm "Eval" graph, zero when the realm does not exist.
 */
function evalRealmNodeCount(): int
{
    $realm = Realm::where('name', EvalFixtureLoader::REALM_NAME)->first();

    if ($realm === null) {
        return 0;
    }

    return test()->graph()->run('MATCH (n {realm_id: $realm}) RETURN count(n) AS nodes', ['realm' => $realm->id])->first()->get('nodes');
}

it('leaves the expected graph nodes in the Eval realm, embeds the manual notes and adds no duplicates on a second run', function () {
    scriptEvalReplies();
    $this->artisan('ithildin:eval', ['--rag' => true])->assertSuccessful();
    $realm = Realm::where('name', EvalFixtureLoader::REALM_NAME)->sole();
    $nodes = evalRealmNodeCount();
    $notes = Note::where('realm_id', $realm->id)->count();
    scriptEvalReplies();

    $this->artisan('ithildin:eval', ['--rag' => true])->assertSuccessful();

    expect($nodes)->toBeGreaterThan(0)
        ->and(evalRealmNodeCount())->toBe($nodes)
        ->and(Note::where('realm_id', $realm->id)->count())->toBe($notes)
        ->and(Note::where('realm_id', $realm->id)->where('origin', NoteOrigin::Manual->value)->exists())->toBeTrue()
        ->and(Note::where('realm_id', $realm->id)->whereDoesntHave('embedding')->count())->toBe(0);
});

it('writes nothing to the graph and embeds nothing when no query model is enabled', function () {
    ModelRoleDefault::where('role', ModelRole::Query)->delete();

    $this->artisan('ithildin:eval', ['--rag' => true])->assertFailed();

    expect(evalRealmNodeCount())->toBe(0)
        ->and($this->fakeModels()->embedRequests())->toBe([]);
});
