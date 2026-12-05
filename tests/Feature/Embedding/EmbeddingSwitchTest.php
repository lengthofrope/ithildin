<?php

use App\ModelProviders\EmbeddingSwitchStatus;
use App\ModelProviders\ModelRole;
use App\Models\EmbeddingSwitch;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
