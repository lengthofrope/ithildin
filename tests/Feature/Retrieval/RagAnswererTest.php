<?php

use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ModelRole;
use App\Models\ModelCall;
use App\Models\ModelRoleDefault;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteEmbedder;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use App\Retrieval\Answer;
use App\Retrieval\CouldNotAnswer;
use App\Retrieval\NoteHit;
use App\Retrieval\RagAnswerer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    config()->set('ithildin.retrieval', ['top_k' => 5, 'min_similarity' => 0.2]);
    $this->realm = Realm::factory()->create();
    $this->member = User::factory()->create();
    app(MembershipManager::class)->add($this->member, $this->realm, RealmRole::Contributor);
});

/**
 * Capture and embed a note in the test realm, shared and by the test member unless the attributes say otherwise.
 *
 * @param array<string, mixed> $attributes
 */
function embeddedAskNote(string $text, array $attributes = []): Note
{
    $note = Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => test()->member->id, 'text' => $text, ...$attributes]);
    app(NoteEmbedder::class)->embed($note);

    return $note;
}

/**
 * Everything the query model was sent in the only chat request, as one string.
 *
 * @param list<array{messages: list<array{role: string, content: string}>}> $requests
 */
function askPrompt(array $requests): string
{
    expect($requests)->toHaveCount(1);

    return collect($requests[0]['messages'])->pluck('content')->implode("\n");
}

it('sends the query model the retrieved notes with their ids, the question and a JSON schema, and nothing else from the realm', function () {
    $anna = embeddedAskNote('Anna lives in Utrecht');
    $moved = embeddedAskNote('Anna moved to Utrecht last spring');
    $garden = embeddedAskNote('The garden needs water');
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Utrecht', 'cited_note_ids' => [$anna->id]]));

    app(RagAnswerer::class)->ask($this->member, $this->realm, 'Where does Anna live in Utrecht');

    expect(askPrompt($this->fakeModels()->chatRequests()))->toContain($anna->id, 'Anna lives in Utrecht', $moved->id, 'Anna moved to Utrecht last spring', 'Where does Anna live in Utrecht')
        ->not->toContain($garden->id)
        ->not->toContain('The garden needs water')
        ->and($this->fakeModels()->chatRequests()[0]['format'])->toMatchArray([
            'type' => 'object',
            'required' => ['answer', 'cited_note_ids'],
        ])
        ->and($this->fakeModels()->chatRequests()[0]['format']['properties']['answer'])->toBe(['type' => 'string', 'minLength' => 1]);
});

it('returns the answer with the cited ids that were retrieved and drops the others', function () {
    $anna = embeddedAskNote('Anna lives in Utrecht');
    $garden = embeddedAskNote('The garden needs water');
    $this->fakeModels()->replyWith(json_encode([
        'answer' => 'Anna lives in Utrecht.',
        'cited_note_ids' => [$garden->id, $anna->id, '00000000-0000-0000-0000-000000000000'],
    ]));

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Where does Anna live');

    expect($answer->text)->toBe('Anna lives in Utrecht.')
        ->and($answer->citedNoteIds)->toBe([$anna->id])
        ->and(array_map(fn (NoteHit $hit): string => $hit->noteId, $answer->hits))->toBe([$anna->id]);
});

it('normalises differently formatted cited ids to the retrieved ids, once each, and still drops unretrieved ones', function () {
    $anna = embeddedAskNote('Anna lives in Utrecht');
    $moved = embeddedAskNote('Anna moved to Utrecht last spring');
    $this->fakeModels()->replyWith(json_encode([
        'answer' => 'Anna lives in Utrecht.',
        'cited_note_ids' => [
            ' ['.strtoupper($moved->id).'] ',
            "\t{$anna->id}\n",
            '['.$moved->id.']',
            strtoupper($anna->id),
            '[00000000-0000-0000-0000-000000000000]',
        ],
    ]));

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Where does Anna live in Utrecht');

    expect($answer->citedNoteIds)->toBe([$moved->id, $anna->id]);
});

it('returns the answer without citations when the query model cites no notes', function () {
    $anna = embeddedAskNote('Anna lives in Utrecht');
    $this->fakeModels()->replyWith(json_encode(['answer' => 'The notes do not say where Anna works.', 'cited_note_ids' => []]));

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Where does Anna work');

    expect($answer->foundNotes())->toBeTrue()
        ->and($answer->text)->toBe('The notes do not say where Anna works.')
        ->and($answer->citedNoteIds)->toBe([])
        ->and(array_map(fn (NoteHit $hit): string => $hit->noteId, $answer->hits))->toBe([$anna->id]);
});

it('never sends or cites a retrieved note the permission filter hides, such as a private note behind a stale graph', function () {
    $author = User::factory()->create();
    app(MembershipManager::class)->add($author, $this->realm, RealmRole::Contributor);
    $private = embeddedAskNote('Anna lives in Utrecht', ['author_id' => $author->id, 'visibility' => 'private']);
    $this->graph()->run('MATCH (k:NoteChunk {note_id: $id}) SET k.visibility = "shared"', ['id' => $private->id]);
    $shared = embeddedAskNote('Anna moved to Utrecht last spring');
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Utrecht', 'cited_note_ids' => [$private->id, $shared->id]]));

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Anna lives in Utrecht');

    expect(askPrompt($this->fakeModels()->chatRequests()))->not->toContain($private->id)
        ->and($answer->citedNoteIds)->toBe([$shared->id])
        ->and(array_map(fn (NoteHit $hit): string => $hit->noteId, $answer->hits))->toBe([$shared->id]);
});

it('answers that no notes match and never calls the query model when no note scores above the threshold', function () {
    config()->set('ithildin.retrieval.min_similarity', 0.99);
    embeddedAskNote('The garden needs water');

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Where does Anna live');

    expect($answer->foundNotes())->toBeFalse()
        ->and($answer->text)->toBe(Answer::NO_MATCHING_NOTES)
        ->and($answer->citedNoteIds)->toBe([])
        ->and($answer->hits)->toBe([])
        ->and($this->fakeModels()->chatRequests())->toBe([])
        ->and(ModelCall::query()->where('role', ModelRole::Query)->count())->toBe(0);
});

it('never calls the query model when every retrieved note is hidden by the permission filter', function () {
    $author = User::factory()->create();
    app(MembershipManager::class)->add($author, $this->realm, RealmRole::Contributor);
    $private = embeddedAskNote('Anna lives in Utrecht', ['author_id' => $author->id, 'visibility' => 'private']);
    $this->graph()->run('MATCH (k:NoteChunk {note_id: $id}) SET k.visibility = "shared"', ['id' => $private->id]);

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Anna lives in Utrecht');

    expect($answer->foundNotes())->toBeFalse()
        ->and($answer->hits)->toBe([])
        ->and(ModelCall::query()->where('role', ModelRole::Query)->count())->toBe(0);
});

it('gives a typed failure instead of an answer when the query model replies with malformed or empty JSON', function (string $reply) {
    embeddedAskNote('Anna lives in Utrecht');
    $this->fakeModels()->replyWith($reply);

    app(RagAnswerer::class)->ask($this->member, $this->realm, 'Where does Anna live');
})->with([
    'not JSON' => 'Anna lives in Utrecht',
    'truncated JSON' => '{"answer": "Anna lives in Utr',
    'empty reply' => '',
    'empty object' => '{}',
    'JSON list' => '["Utrecht"]',
    'no citations field' => '{"answer": "Utrecht"}',
    'no answer field' => '{"cited_note_ids": []}',
    'answer not a string' => '{"answer": ["Utrecht"], "cited_note_ids": []}',
    'blank answer' => '{"answer": "  ", "cited_note_ids": []}',
    'citations not a list' => '{"answer": "Utrecht", "cited_note_ids": "abc"}',
    'citation not a string' => '{"answer": "Utrecht", "cited_note_ids": [42]}',
])->throws(CouldNotAnswer::class);

it('gives a typed failure that keeps the cause and the hits sent to the query model, and only those, when the query model call fails', function () {
    askContextSize(16000);
    collect([2000, 6000, 10000, 14000, 18000])->each(fn (int $at): Note => longAskNote($at));
    $timeout = new ModelTimeout('Query model timed out.');
    $this->fakeModels()->failWith($timeout);

    expect(fn () => app(RagAnswerer::class)->ask($this->member, $this->realm, 'Anna lives in Utrecht'))
        ->toThrow(function (CouldNotAnswer $failure) use ($timeout) {
            $sent = askPrompt($this->fakeModels()->chatRequests());
            $ids = array_map(fn (NoteHit $hit): string => $hit->noteId, $failure->hits);
            expect($failure->getPrevious())->toBe($timeout)
                ->and($ids)->toHaveCount(2)
                ->and($sent)->toContain(...$ids);
        });
});

it('gives a typed failure without hits when the question cannot be embedded', function () {
    embeddedAskNote('Anna lives in Utrecht');
    $this->fakeModels()->failEmbeddingsWith(new ModelHttpError(500));

    expect(fn () => app(RagAnswerer::class)->ask($this->member, $this->realm, 'Where does Anna live'))
        ->toThrow(fn (CouldNotAnswer $failure) => expect($failure->getPrevious())->toBeInstanceOf(ModelHttpError::class)->and($failure->hits)->toBe([]));
});

it('gives a typed failure that keeps the cause when the realm has no usable query model', function () {
    embeddedAskNote('Anna lives in Utrecht');
    ModelRoleDefault::query()->where('role', ModelRole::Query)->delete();

    expect(fn () => app(RagAnswerer::class)->ask($this->member, $this->realm, 'Where does Anna live'))
        ->toThrow(fn (CouldNotAnswer $failure) => expect($failure->getPrevious())->toBeInstanceOf(ModelNotConfigured::class));
});

/**
 * A 20,000-character note in the test realm whose only words matching the question, "Anna lives in Utrecht" three times, sit at the given offset.
 */
function longAskNote(int $at): Note
{
    $filler = implode(' ', array_map(fn (int $word): string => "f{$word}q", range(1, 4000)));
    $text = mb_substr(mb_substr($filler, 0, $at).' '.str_repeat('Anna lives in Utrecht ', 3).mb_substr($filler, $at), 0, 20000);

    return embeddedAskNote($text);
}

/**
 * Give the realm's query model the context size, null for none.
 */
function askContextSize(?int $contextSize): void
{
    ModelRoleDefault::query()->where('role', ModelRole::Query)->firstOrFail()->providerModel->update(['context_size' => $contextSize]);
}

/**
 * The note blocks of the system prompt in the only chat request, without the instructions above them.
 *
 * @param list<array{messages: list<array{role: string, content: string}>}> $requests
 */
function askNoteContext(array $requests): string
{
    expect($requests)->toHaveCount(1);
    $system = $requests[0]['messages'][0]['content'];

    return mb_substr($system, mb_strpos($system, "\n\n[") + 2);
}

it('keeps five 20,000-character notes within the character budget of a small query model context', function () {
    askContextSize(16000);
    foreach ([2000, 6000, 10000, 14000, 18000] as $at) {
        longAskNote($at);
    }
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Utrecht', 'cited_note_ids' => []]));

    app(RagAnswerer::class)->ask($this->member, $this->realm, 'Anna lives in Utrecht');

    expect(mb_strlen(askNoteContext($this->fakeModels()->chatRequests())))->toBeLessThanOrEqual(16000 * 3 - 4000 * 3);
});

it('leaves notes beyond the budget out of the prompt, the hits and the allowed citations', function () {
    askContextSize(16000);
    $notes = collect([2000, 6000, 10000, 14000, 18000])->map(fn (int $at): Note => longAskNote($at));
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Utrecht', 'cited_note_ids' => $notes->pluck('id')->all()]));

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Anna lives in Utrecht');

    $kept = array_map(fn (NoteHit $hit): string => $hit->noteId, $answer->hits);
    $dropped = $notes->pluck('id')->diff($kept)->all();
    expect($kept)->toHaveCount(2)
        ->and($answer->citedNoteIds)->toEqualCanonicalizing($kept)
        ->and(askPrompt($this->fakeModels()->chatRequests()))->not->toContain(...$dropped);
});

it('keeps the hits sent to the query model, and only those, on the failure for a blank answer', function () {
    askContextSize(16000);
    collect([2000, 6000, 10000, 14000, 18000])->each(fn (int $at): Note => longAskNote($at));
    $this->fakeModels()->replyWith('{"answer": "", "cited_note_ids": []}');

    expect(fn () => app(RagAnswerer::class)->ask($this->member, $this->realm, 'Anna lives in Utrecht'))
        ->toThrow(function (CouldNotAnswer $failure) {
            $sent = askPrompt($this->fakeModels()->chatRequests());
            $ids = array_map(fn (NoteHit $hit): string => $hit->noteId, $failure->hits);
            expect($ids)->toHaveCount(2)
                ->and($sent)->toContain(...$ids);
        });
});

it('cuts the first note that does not fit to a window around its best chunk', function () {
    askContextSize(16000);
    $notes = collect([18500, 18700, 18900])->map(fn (int $at): Note => longAskNote($at))->keyBy('id');
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Utrecht', 'cited_note_ids' => []]));

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Anna lives in Utrecht');

    [$whole, $cut] = $answer->hits;
    $context = askNoteContext($this->fakeModels()->chatRequests());
    expect($cut->chunkStart)->toBeGreaterThan(16000)
        ->and($context)->toContain($notes[$whole->noteId]->text)
        ->toContain(mb_substr($notes[$cut->noteId]->text, $cut->chunkStart, $cut->chunkLength))
        ->not->toContain($notes[$cut->noteId]->text);
});

it('sends short notes in full and keeps them all in the hits when they fit the budget', function () {
    askContextSize(4096);
    $notes = collect(['Anna lives in Utrecht', 'Anna moved to Utrecht last spring', 'Utrecht is where Anna works'])->map(fn (string $text): Note => embeddedAskNote($text));
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Utrecht', 'cited_note_ids' => []]));

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Anna lives in Utrecht');

    expect(askNoteContext($this->fakeModels()->chatRequests()))->toContain(...$notes->map(fn (Note $note): string => "[{$note->id}]\n{$note->text}")->all())
        ->and(array_map(fn (NoteHit $hit): string => $hit->noteId, $answer->hits))->toEqualCanonicalizing($notes->pluck('id')->all());
});

it('budgets with the configured fallback context size when the query model has none', function () {
    askContextSize(null);
    config()->set('ithildin.retrieval.fallback_context_size', 16000);
    collect([2000, 6000, 10000])->each(fn (int $at): Note => longAskNote($at));
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Utrecht', 'cited_note_ids' => []]));

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Anna lives in Utrecht');

    expect($answer->hits)->toHaveCount(2)
        ->and(mb_strlen(askNoteContext($this->fakeModels()->chatRequests())))->toBe(16000 * 3 - 4000 * 3 - mb_strlen('Anna lives in Utrecht'));
});

it('labels a cut note as an excerpt, explains excerpts in the system prompt and still maps a citation of it', function () {
    askContextSize(16000);
    collect([18500, 18700, 18900])->each(fn (int $at): Note => longAskNote($at));
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Utrecht', 'cited_note_ids' => []]));
    [$whole, $cut] = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Anna lives in Utrecht')->hits;
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Utrecht', 'cited_note_ids' => ["[{$cut->noteId}]"]]));

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Anna lives in Utrecht');

    $system = $this->fakeModels()->chatRequests()[1]['messages'][0]['content'];
    expect($system)->toContain("[{$cut->noteId}] (excerpt)\n")
        ->toContain("[{$whole->noteId}]\n")
        ->not->toContain("[{$whole->noteId}] (excerpt)")
        ->toContain('(excerpt)" is only part of that note')
        ->and($answer->citedNoteIds)->toBe([$cut->noteId]);
});

it('subtracts the question length from the note budget', function () {
    askContextSize(16000);
    collect([2000, 6000, 10000])->each(fn (int $at): Note => longAskNote($at));
    $question = trim(str_repeat('Anna lives in Utrecht ', 90));
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Utrecht', 'cited_note_ids' => []]));

    app(RagAnswerer::class)->ask($this->member, $this->realm, $question);

    expect(mb_strlen(askNoteContext($this->fakeModels()->chatRequests())))->toBe(16000 * 3 - 4000 * 3 - mb_strlen($question));
});

it('still sends the top note as a window of its best chunk when the question takes up the whole note budget', function () {
    askContextSize(2048);
    $notes = collect([2000, 6000])->map(fn (int $at): Note => longAskNote($at))->keyBy('id');
    $question = trim(str_repeat('Anna lives in Utrecht ', 180));
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Utrecht', 'cited_note_ids' => []]));

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, $question);

    [$top] = $answer->hits;
    expect($answer->hits)->toHaveCount(1)
        ->and(askNoteContext($this->fakeModels()->chatRequests()))
        ->toBe("[{$top->noteId}] (excerpt)\n".mb_substr($notes[$top->noteId]->text, $top->chunkStart, $top->chunkLength));
});

it('budgets with the configured fallback context size when the query model has a context size of zero or less', function (int $contextSize) {
    askContextSize($contextSize);
    config()->set('ithildin.retrieval.fallback_context_size', 16000);
    collect([2000, 6000, 10000])->each(fn (int $at): Note => longAskNote($at));
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Utrecht', 'cited_note_ids' => []]));

    $answer = app(RagAnswerer::class)->ask($this->member, $this->realm, 'Anna lives in Utrecht');

    expect($answer->hits)->toHaveCount(2)
        ->and(mb_strlen(askNoteContext($this->fakeModels()->chatRequests())))->toBe(16000 * 3 - 4000 * 3 - mb_strlen('Anna lives in Utrecht'));
})->with([0, -1]);
