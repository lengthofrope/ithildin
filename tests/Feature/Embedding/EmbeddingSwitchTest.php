<?php

use App\ModelProviders\EmbeddingSwitches;
use App\ModelProviders\EmbeddingSwitchStatus;
use App\ModelProviders\Exceptions\EmbeddingSwitchRefused;
use App\ModelProviders\Exceptions\ExternalModelRefused;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\SwitchRealmEmbeddings;
use App\ModelProviders\ModelRole;
use App\Models\EmbeddingSwitch;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
