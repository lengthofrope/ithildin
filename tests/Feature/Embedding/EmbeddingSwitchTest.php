<?php

use App\ModelProviders\EmbeddingSwitches;
use App\ModelProviders\EmbeddingSwitchStatus;
use App\ModelProviders\Exceptions\EmbeddingSwitchRefused;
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
