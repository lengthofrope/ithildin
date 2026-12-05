<?php

use App\ModelProviders\EmbeddingSwitches;
use App\ModelProviders\EmbeddingSwitchStatus;
use App\ModelProviders\Exceptions\EmbeddingSwitchRefused;
use App\ModelProviders\Exceptions\ExternalModelRefused;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\SwitchRealmEmbeddings;
use App\ModelProviders\ModelRole;
use App\Extraction\EmbedEntityNames;
use App\Graph\NoteGraphWriter;
use App\Models\EmbeddingSwitch;
use App\Models\Note;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use App\Models\User;
use App\Notes\EmbeddingStatus;
use App\Notes\NoteEmbedder;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use App\Retrieval\NoteSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use App\ModelProviders\DriverRegistry;
use Tests\Support\FakeModelDriver;
use Tests\Support\MarkerFailingEmbeddingsDriver;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * The seeded default embeddings model.
 */
function switchCurrentModel(): ProviderModel
{
    return ModelRoleDefault::query()->where('role', ModelRole::Embeddings)->sole()->providerModel;
}

/**
 * Create an enabled provider at the location with one model, able to embed unless told otherwise.
 */
function switchTargetModel(string $name = 'bge-m3', string $location = 'local', bool $embeddings = true): ProviderModel
{
    $provider = ModelProvider::query()->create([
        'name' => "Switch provider {$name}",
        'driver' => $location === 'local' ? 'ollama' : 'openai_compatible',
        'base_url' => "https://{$name}.example",
        'enabled' => true,
        'data_location' => $location,
    ]);

    return ProviderModel::query()->create([
        'model_provider_id' => $provider->id,
        'name' => $name,
        'embeddings' => $embeddings,
        'dimensions' => $embeddings ? 16 : null,
    ]);
}

/**
 * Register the marker-failing driver next to the fake drivers and create a local target model on it.
 */
function switchFailingTargetModel(): ProviderModel
{
    $names = app(DriverRegistry::class)->names();
    app()->instance(DriverRegistry::class, new DriverRegistry(app(), [
        ...array_fill_keys($names, FakeModelDriver::class),
        MarkerFailingEmbeddingsDriver::NAME => MarkerFailingEmbeddingsDriver::class,
    ]));
    $model = switchTargetModel('fragile-embed');
    $model->provider->update(['driver' => MarkerFailingEmbeddingsDriver::NAME]);

    return $model->fresh();
}

it('stores a switch per realm with its models, actor, status and counters', function () {
    $realm = Realm::factory()->create();
    $actor = User::factory()->create();
    $target = switchTargetModel();

    $switch = EmbeddingSwitch::query()->create([
        'realm_id' => $realm->id,
        'from_provider_model_id' => switchCurrentModel()->id,
        'to_provider_model_id' => $target->id,
        'actor_id' => $actor->id,
    ])->fresh();

    expect($switch->status)->toBe(EmbeddingSwitchStatus::Queued)
        ->and($switch->status->isOpen())->toBeTrue()
        ->and([$switch->total, $switch->embedded, $switch->failed])->toBe([0, 0, 0])
        ->and($switch->realm->is($realm))->toBeTrue()
        ->and($switch->fromModel->is(switchCurrentModel()))->toBeTrue()
        ->and($switch->toModel->is($target))->toBeTrue()
        ->and($switch->actor->is($actor))->toBeTrue()
        ->and(EmbeddingSwitchStatus::Running->isOpen())->toBeTrue()
        ->and(EmbeddingSwitchStatus::Done->isOpen())->toBeFalse()
        ->and(EmbeddingSwitchStatus::Failed->isOpen())->toBeFalse();
});

it('starts a switch from the current model and queues the job', function () {
    Queue::fake();
    $realm = Realm::factory()->create();
    $actor = User::factory()->create();
    $target = switchTargetModel();

    $switch = app(EmbeddingSwitches::class)->start($actor, $realm, $target);

    expect($switch->status)->toBe(EmbeddingSwitchStatus::Queued)
        ->and($switch->realm_id)->toBe($realm->id)
        ->and($switch->from_provider_model_id)->toBe(switchCurrentModel()->id)
        ->and($switch->to_provider_model_id)->toBe($target->id)
        ->and($switch->actor_id)->toBe($actor->id);
    Queue::assertPushed(SwitchRealmEmbeddings::class, fn (SwitchRealmEmbeddings $job) => $job->switchId === $switch->id);
});

it('refuses a model without embeddings', function () {
    Queue::fake();
    $realm = Realm::factory()->create();

    expect(fn () => app(EmbeddingSwitches::class)->start(User::factory()->create(), $realm, switchTargetModel('chat-only', embeddings: false)))
        ->toThrow(EmbeddingSwitchRefused::class, 'cannot make embeddings');
    expect(EmbeddingSwitch::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('refuses the model the realm already uses', function () {
    Queue::fake();
    $realm = Realm::factory()->create();

    expect(fn () => app(EmbeddingSwitches::class)->start(User::factory()->create(), $realm, switchCurrentModel()))
        ->toThrow(EmbeddingSwitchRefused::class, 'already uses');
    Queue::assertNothingPushed();
});

it('refuses an external model for a local-only realm', function () {
    Queue::fake();
    $realm = Realm::factory()->create();
    DB::table('realms')->where('id', $realm->id)->update(['local_models_only' => true]);

    expect(fn () => app(EmbeddingSwitches::class)->start(User::factory()->create(), $realm, switchTargetModel('cloud-embed', 'eu')))
        ->toThrow(EmbeddingSwitchRefused::class, 'only allows local models');
    Queue::assertNothingPushed();
});

it('refuses a model on a disabled provider', function () {
    Queue::fake();
    $target = switchTargetModel('disabled-embed');
    $target->provider->update(['enabled' => false]);

    expect(fn () => app(EmbeddingSwitches::class)->start(User::factory()->create(), Realm::factory()->create(), $target->fresh()))
        ->toThrow(EmbeddingSwitchRefused::class, 'disabled provider');
    Queue::assertNothingPushed();
});

it('refuses a second open switch for the realm and allows one after a failed switch', function () {
    Queue::fake();
    $realm = Realm::factory()->create();
    $actor = User::factory()->create();
    $switches = app(EmbeddingSwitches::class);
    $first = $switches->start($actor, $realm, switchTargetModel('first'));

    expect(fn () => $switches->start($actor, $realm, switchTargetModel('second')))
        ->toThrow(EmbeddingSwitchRefused::class, 'already switching');

    $first->update(['status' => EmbeddingSwitchStatus::Failed]);
    expect($switches->start($actor, $realm, switchTargetModel('third'))->status)->toBe(EmbeddingSwitchStatus::Queued);
});

it('lets another realm switch while one realm is switching', function () {
    Queue::fake();
    $actor = User::factory()->create();
    $target = switchTargetModel();
    app(EmbeddingSwitches::class)->start($actor, Realm::factory()->create(), $target);

    app(EmbeddingSwitches::class)->start($actor, Realm::factory()->create(), $target);

    expect(EmbeddingSwitch::query()->open()->count())->toBe(2);
});

/**
 * Write an open switch for the realm straight into the table, without queueing its job.
 */
function switchOpenFor(Realm $realm, ProviderModel $target, EmbeddingSwitchStatus $status = EmbeddingSwitchStatus::Running): EmbeddingSwitch
{
    return EmbeddingSwitch::query()->create([
        'realm_id' => $realm->id,
        'from_provider_model_id' => switchCurrentModel()->id,
        'to_provider_model_id' => $target->id,
        'status' => $status,
    ]);
}

it('hands out no pending embeddings client without an open switch', function () {
    $realm = Realm::factory()->create();
    switchOpenFor($realm, switchTargetModel('done-target'), EmbeddingSwitchStatus::Done);
    switchOpenFor($realm, switchTargetModel('failed-target'), EmbeddingSwitchStatus::Failed);

    expect(app(ModelClientFactory::class)->pendingEmbeddings($realm))->toBeNull();
});

it('hands out the target as pending client during a switch while embeddings keeps the old model', function () {
    $realm = Realm::factory()->create();
    $target = switchTargetModel();
    switchOpenFor($realm, $target, EmbeddingSwitchStatus::Queued);
    $factory = app(ModelClientFactory::class);

    expect($factory->pendingEmbeddings($realm)->model()->is($target))->toBeTrue()
        ->and($factory->embeddings($realm)->model()->is(switchCurrentModel()))->toBeTrue()
        ->and($factory->pendingEmbeddings(Realm::factory()->create()))->toBeNull();
});

it('refuses an external pending client for a local-only realm even when the switch was written straight into the database', function () {
    $realm = Realm::factory()->create();
    DB::table('realms')->where('id', $realm->id)->update(['local_models_only' => true]);
    switchOpenFor($realm, switchTargetModel('cloud-embed', 'us'));

    expect(fn () => app(ModelClientFactory::class)->pendingEmbeddings($realm))->toThrow(ExternalModelRefused::class);
});

it('refuses a pending client whose provider was disabled during the switch', function () {
    $realm = Realm::factory()->create();
    $target = switchTargetModel('disabled-later');
    switchOpenFor($realm, $target);
    $target->provider->update(['enabled' => false]);

    expect(fn () => app(ModelClientFactory::class)->pendingEmbeddings($realm))
        ->toThrow(App\ModelProviders\Exceptions\ModelNotConfigured::class, 'disabled provider');
});

/**
 * The ids of the embeddings models whose chunks the note has, sorted.
 *
 * @return list<int>
 */
function switchChunkModels(Note $note): array
{
    return collect(test()->graph()->run(
        'MATCH (k:NoteChunk {note_id: $id}) RETURN DISTINCT k.embedding_model_id AS model ORDER BY model',
        ['id' => $note->id],
    ))->map(fn ($row) => $row->get('model'))->all();
}

it('embeds a note captured during a switch with both models and records the old one', function () {
    $realm = Realm::factory()->create();
    $target = switchTargetModel();
    switchOpenFor($realm, $target);
    $note = Note::factory()->create(['realm_id' => $realm->id]);

    app(NoteEmbedder::class)->embed($note);

    expect(switchChunkModels($note))->toBe(collect([switchCurrentModel()->id, $target->id])->sort()->values()->all())
        ->and($note->fresh()->embedding->provider_model_id)->toBe(switchCurrentModel()->id)
        ->and($note->fresh()->embedding->status)->toBe(EmbeddingStatus::Embedded);
});

it('keeps a capture embedded with the old model when the target fails during a switch', function () {
    $realm = Realm::factory()->create();
    switchOpenFor($realm, switchFailingTargetModel());
    $note = Note::factory()->create(['realm_id' => $realm->id, 'text' => 'An '.MarkerFailingEmbeddingsDriver::MARKER.' note']);

    app(NoteEmbedder::class)->embed($note);

    expect(switchChunkModels($note))->toBe([switchCurrentModel()->id])
        ->and($note->fresh()->embedding->status)->toBe(EmbeddingStatus::Embedded);
});

it('removes a note\'s chunks of other models when it embeds without an open switch', function () {
    $realm = Realm::factory()->create();
    $note = Note::factory()->create(['realm_id' => $realm->id]);
    app(NoteGraphWriter::class)->write($note, [['position' => 0, 'start' => 0, 'length' => 4, 'embedding' => [0.1, 0.2]]], 999);

    app(NoteEmbedder::class)->embed($note);

    expect(switchChunkModels($note))->toBe([switchCurrentModel()->id]);
});

it('searches only the old model chunks during a switch', function () {
    config()->set('ithildin.retrieval', ['top_k' => 5, 'min_similarity' => 0.2]);
    $realm = Realm::factory()->create();
    $member = User::factory()->create();
    app(MembershipManager::class)->add($member, $realm, RealmRole::Contributor);
    $target = switchTargetModel();
    $old = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $member->id, 'text' => 'Anna plays the cello']);
    app(NoteEmbedder::class)->embed($old);
    switchOpenFor($realm, $target);
    $onlyNew = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $member->id, 'text' => 'Anna plays the cello too']);
    app(NoteGraphWriter::class)->write($onlyNew, [['position' => 0, 'start' => 0, 'length' => 10, 'embedding' => array_fill(0, 16, 0.25)]], $target->id);

    $hits = app(NoteSearch::class)->search($member, $realm, 'Anna cello');

    expect(array_map(fn ($hit) => $hit->noteId, $hits))->toBe([$old->id]);
});

/**
 * Create a realm with a member and shared notes embedded with its current model.
 *
 * @return array{0: Realm, 1: User, 2: list<Note>}
 */
function switchRealmWithNotes(string ...$texts): array
{
    $realm = Realm::factory()->create();
    $member = User::factory()->create();
    app(MembershipManager::class)->add($member, $realm, RealmRole::Contributor);
    $notes = array_map(function (string $text) use ($realm, $member): Note {
        $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $member->id, 'text' => $text]);
        app(NoteEmbedder::class)->embed($note);

        return $note;
    }, $texts);

    return [$realm, $member, $notes];
}

it('moves the realm to the target once every note is embedded with it', function () {
    Queue::fake([EmbedEntityNames::class]);
    config()->set('ithildin.retrieval', ['top_k' => 5, 'min_similarity' => 0.2]);
    [$realm, $member, $notes] = switchRealmWithNotes('Anna plays the cello', 'Bram builds boats');
    $target = switchTargetModel();

    $switch = app(EmbeddingSwitches::class)->start(User::factory()->create(), $realm, $target)->fresh();

    expect($switch->status)->toBe(EmbeddingSwitchStatus::Done)
        ->and([$switch->total, $switch->embedded, $switch->failed])->toBe([2, 2, 0])
        ->and($switch->started_at)->not->toBeNull()
        ->and($switch->finished_at)->not->toBeNull()
        ->and(RealmModelSetting::query()->where('realm_id', $realm->id)->where('role', ModelRole::Embeddings)->sole()->provider_model_id)->toBe($target->id)
        ->and(app(ModelClientFactory::class)->embeddings($realm)->model()->is($target))->toBeTrue()
        ->and(app(ModelClientFactory::class)->pendingEmbeddings($realm))->toBeNull();

    foreach ($notes as $note) {
        expect(switchChunkModels($note))->toBe([$target->id])
            ->and($note->fresh()->embedding->provider_model_id)->toBe($target->id)
            ->and($note->fresh()->embedding->status)->toBe(EmbeddingStatus::Embedded);
    }

    Queue::assertPushed(EmbedEntityNames::class, fn (EmbedEntityNames $job) => $job->realmId === $realm->id);
    $hits = app(NoteSearch::class)->search($member, $realm, 'Anna cello');
    expect($hits[0]->noteId)->toBe($notes[0]->id);
});

it('removes the realm pin when the target is the default', function () {
    Queue::fake([EmbedEntityNames::class]);
    $pinned = switchTargetModel('pinned-embed');
    $realm = Realm::factory()->create();
    RealmModelSetting::query()->create(['realm_id' => $realm->id, 'role' => ModelRole::Embeddings, 'provider_model_id' => $pinned->id]);
    $note = Note::factory()->create(['realm_id' => $realm->id]);
    app(NoteEmbedder::class)->embed($note);

    $switch = app(EmbeddingSwitches::class)->start(User::factory()->create(), $realm, switchCurrentModel())->fresh();

    expect($switch->status)->toBe(EmbeddingSwitchStatus::Done)
        ->and($switch->from_provider_model_id)->toBe($pinned->id)
        ->and(RealmModelSetting::query()->where('realm_id', $realm->id)->exists())->toBeFalse()
        ->and(switchChunkModels($note))->toBe([switchCurrentModel()->id]);
});

it('leaves withdrawn notes out of the switch', function () {
    Queue::fake([EmbedEntityNames::class]);
    [$realm, , $notes] = switchRealmWithNotes('Kept note', 'Withdrawn note');
    DB::table('notes')->where('id', $notes[1]->id)->update(['withdrawn_at' => now()]);

    $switch = app(EmbeddingSwitches::class)->start(User::factory()->create(), $realm, switchTargetModel())->fresh();

    expect($switch->status)->toBe(EmbeddingSwitchStatus::Done)
        ->and([$switch->total, $switch->embedded])->toBe([1, 1]);
});

it('fails the switch when a note fails and keeps the old model active with the new chunks in place', function () {
    Queue::fake([EmbedEntityNames::class]);
    [$realm, , $notes] = switchRealmWithNotes('A good note', 'An '.MarkerFailingEmbeddingsDriver::MARKER.' note');
    $target = switchFailingTargetModel();

    $switch = app(EmbeddingSwitches::class)->start(User::factory()->create(), $realm, $target)->fresh();

    expect($switch->status)->toBe(EmbeddingSwitchStatus::Failed)
        ->and([$switch->total, $switch->embedded, $switch->failed])->toBe([2, 1, 1])
        ->and($switch->error)->toContain('cannot embed')
        ->and($switch->finished_at)->not->toBeNull()
        ->and(RealmModelSetting::query()->where('realm_id', $realm->id)->exists())->toBeFalse()
        ->and(app(ModelClientFactory::class)->embeddings($realm)->model()->is(switchCurrentModel()))->toBeTrue()
        ->and(app(ModelClientFactory::class)->pendingEmbeddings($realm))->toBeNull()
        ->and(switchChunkModels($notes[0]))->toBe([switchCurrentModel()->id, $target->id])
        ->and(switchChunkModels($notes[1]))->toBe([switchCurrentModel()->id])
        ->and($notes[0]->fresh()->embedding->provider_model_id)->toBe(switchCurrentModel()->id);
    Queue::assertNotPushed(EmbedEntityNames::class);
});

it('retries a failed switch with only the notes that are still missing', function () {
    Queue::fake([EmbedEntityNames::class]);
    [$realm, , $notes] = switchRealmWithNotes('A good note', 'An '.MarkerFailingEmbeddingsDriver::MARKER.' note');
    $target = switchFailingTargetModel();
    $switch = app(EmbeddingSwitches::class)->start(User::factory()->create(), $realm, $target);
    app()->instance(DriverRegistry::class, new DriverRegistry(app(), [
        ...array_fill_keys(app(DriverRegistry::class)->names(), FakeModelDriver::class),
    ]));
    $before = count($this->fakeModels()->embedRequests());

    $retried = app(EmbeddingSwitches::class)->retry($switch->fresh())->fresh();

    $requests = array_slice($this->fakeModels()->embedRequests(), $before);
    expect($requests)->toHaveCount(1)
        ->and($requests[0]['model'])->toBe($target->name)
        ->and($requests[0]['inputs'][0])->toContain(MarkerFailingEmbeddingsDriver::MARKER)
        ->and($retried->status)->toBe(EmbeddingSwitchStatus::Done)
        ->and([$retried->total, $retried->embedded, $retried->failed])->toBe([2, 2, 0])
        ->and($retried->error)->toBeNull()
        ->and(app(ModelClientFactory::class)->embeddings($realm)->model()->is($target))->toBeTrue()
        ->and(switchChunkModels($notes[1]))->toBe([$target->id]);
});

it('refuses to retry a switch that did not fail or that a newer switch replaced', function () {
    Queue::fake();
    $realm = Realm::factory()->create();
    $actor = User::factory()->create();
    $switches = app(EmbeddingSwitches::class);
    $first = $switches->start($actor, $realm, switchTargetModel('first'));

    expect(fn () => $switches->retry($first))->toThrow(EmbeddingSwitchRefused::class, 'Only a failed switch');

    $first->update(['status' => EmbeddingSwitchStatus::Failed]);
    $switches->start($actor, $realm, switchTargetModel('second'));

    expect(fn () => $switches->retry($first->fresh()))->toThrow(EmbeddingSwitchRefused::class, 'newer switch');
    Queue::assertPushed(SwitchRealmEmbeddings::class, 2);
});

it('marks the switch failed when the job stops on an unexpected error', function () {
    $realm = Realm::factory()->create();
    DB::table('realms')->where('id', $realm->id)->update(['local_models_only' => true]);
    $switch = switchOpenFor($realm, switchTargetModel('cloud-embed', 'eu'), EmbeddingSwitchStatus::Queued);

    expect(fn () => SwitchRealmEmbeddings::dispatchSync($switch->id))->toThrow(ExternalModelRefused::class);

    expect($switch->fresh()->status)->toBe(EmbeddingSwitchStatus::Failed)
        ->and($switch->fresh()->error)->toContain('only allows local models')
        ->and(app(ModelClientFactory::class)->embeddings($realm)->model()->is(switchCurrentModel()))->toBeTrue();
});
