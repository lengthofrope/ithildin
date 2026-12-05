<?php

use App\ModelProviders\ChatMessage;
use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\ModelProviders\ToolCall;
use App\ModelProviders\ToolDefinition;
use App\Models\ModelCall;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Create an enabled or disabled provider with one model of the given capabilities.
 *
 * @param  array<string, mixed>  $capabilities
 */
function providerModel(string $name, array $capabilities, bool $enabled = true): ProviderModel
{
    $provider = ModelProvider::query()->create([
        'name' => "Provider for {$name}",
        'driver' => 'ollama',
        'base_url' => 'http://other-ollama:11434',
        'enabled' => $enabled,
        'data_location' => 'local',
    ]);

    return ProviderModel::query()->create(['model_provider_id' => $provider->id, 'name' => $name, ...$capabilities]);
}

/**
 * Point the realm's role at the model.
 */
function overrideRole(Realm $realm, ModelRole $role, ProviderModel $model): void
{
    RealmModelSetting::query()->create(['realm_id' => $realm->id, 'role' => $role, 'provider_model_id' => $model->id]);
}

/**
 * The model the seed made the default for the role.
 */
function defaultModel(ModelRole $role): ProviderModel
{
    return ModelRoleDefault::query()->where('role', $role)->sole()->providerModel;
}

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->factory = app(ModelClientFactory::class);
});

it('returns the default embeddings model for a realm without override', function () {
    expect($this->factory->embeddings($this->realm)->model()->id)->toBe(defaultModel(ModelRole::Embeddings)->id);
});

it('returns the default chat model for the query and extraction roles', function () {
    expect($this->factory->chat(ModelRole::Query, $this->realm)->model()->id)->toBe(defaultModel(ModelRole::Query)->id)
        ->and($this->factory->chat(ModelRole::Extraction, $this->realm)->model()->id)->toBe(defaultModel(ModelRole::Extraction)->id);
});

it('returns the realm override when one is set, only for that realm', function () {
    $override = providerModel('mxbai-embed-large', ['embeddings' => true, 'dimensions' => 1024]);
    overrideRole($this->realm, ModelRole::Embeddings, $override);

    expect($this->factory->embeddings($this->realm)->model()->id)->toBe($override->id)
        ->and($this->factory->embeddings(Realm::factory()->create())->model()->id)->toBe(defaultModel(ModelRole::Embeddings)->id);
});

it('falls back to the default when the override provider is disabled', function () {
    overrideRole($this->realm, ModelRole::Query, providerModel('llama3.1:8b', ['tool_calling' => true], enabled: false));

    expect($this->factory->chat(ModelRole::Query, $this->realm)->model()->id)->toBe(defaultModel(ModelRole::Query)->id);
});

it('throws ModelNotConfigured when the role has no default', function () {
    ModelRoleDefault::query()->where('role', ModelRole::Extraction)->delete();

    $this->factory->chat(ModelRole::Extraction, $this->realm);
})->throws(ModelNotConfigured::class, 'extraction');

it('throws ModelNotConfigured when the default provider is disabled', function () {
    ModelProvider::query()->where('name', 'Ollama local')->update(['enabled' => false]);

    $this->factory->embeddings($this->realm);
})->throws(ModelNotConfigured::class, 'embeddings');

it('throws ModelCapabilityMissing naming role, model and capability', function () {
    overrideRole($this->realm, ModelRole::Query, defaultModel(ModelRole::Embeddings));

    expect(fn () => $this->factory->chat(ModelRole::Query, $this->realm))->toThrow(
        ModelCapabilityMissing::class,
        'Model "'.config('ithildin.ollama.embedding_model').'" is configured for the query role but lacks the tool_calling capability.',
    );
});

it('checks the capability of the default too', function () {
    ModelRoleDefault::query()->where('role', ModelRole::Embeddings)->update(['provider_model_id' => defaultModel(ModelRole::Query)->id]);

    $this->factory->embeddings($this->realm);
})->throws(ModelCapabilityMissing::class, 'embeddings');

it('refuses a chat client for the embeddings role', function () {
    $this->factory->chat(ModelRole::Embeddings, $this->realm);
})->throws(InvalidArgumentException::class);

it('sends embeddings through the driver of the resolved model with the right purpose', function () {
    $client = $this->factory->embeddings($this->realm);

    $documents = $client->embedDocuments(['first note', 'second note']);
    $query = $client->embedQuery('a question');

    $requests = $this->fakeModels()->embedRequests();

    expect($documents)->toHaveCount(2)
        ->and($query)->toHaveCount(config('ithildin.ollama.embedding_dimensions'))
        ->and($requests[0]['purpose'])->toBe(EmbeddingPurpose::Document)
        ->and($requests[1]['purpose'])->toBe(EmbeddingPurpose::Query)
        ->and($requests[1]['inputs'])->toBe(['a question'])
        ->and($requests[0]['model'])->toBe(config('ithildin.ollama.embedding_model'));
});

it('sends chat through the driver of the resolved model', function () {
    $this->fakeModels()->replyWith('{"answer":"yes"}');

    $reply = $this->factory->chat(ModelRole::Query, $this->realm)->chat([['role' => 'user', 'content' => 'hi']], ['type' => 'object']);

    expect($reply)->toBe('{"answer":"yes"}')
        ->and($this->fakeModels()->chatRequests()[0]['model'])->toBe(config('ithildin.ollama.chat_model'))
        ->and($this->fakeModels()->chatRequests()[0]['format'])->toBe(['type' => 'object']);
});

it('sends tool chat through the driver of the resolved model and logs it as chat_tools', function () {
    $call = new ToolCall('call_1', 'find_entity', ['name' => 'Anna']);
    $tool = new ToolDefinition('find_entity', 'Find an entity.', ['type' => 'object']);
    $this->fakeModels()->replyWithToolCalls($call);

    $client = $this->factory->chat(ModelRole::Query, $this->realm);
    $reply = $client->chatWithTools([ChatMessage::user('Who is Anna?')], [$tool]);

    expect($client->supportsTools())->toBeTrue()
        ->and($reply->toolCalls)->toBe([$call])
        ->and($this->fakeModels()->toolChatRequests()[0]['tools'])->toBe([$tool])
        ->and($this->fakeModels()->toolChatRequests()[0]['model'])->toBe(config('ithildin.ollama.chat_model'));

    $logged = ModelCall::query()->sole();

    expect($logged->operation)->toBe('chat_tools')
        ->and($logged->role)->toBe(ModelRole::Query)
        ->and($logged->realm_id)->toBe($this->realm->id)
        ->and($logged->provider_model_id)->toBe(defaultModel(ModelRole::Query)->id)
        ->and($logged->succeeded)->toBeTrue();
});

it('refuses tool chat on a model without tool calling without sending a request or logging a call', function () {
    overrideRole($this->realm, ModelRole::Extraction, providerModel('structured-only', ['structured_output' => true]));

    $client = $this->factory->chat(ModelRole::Extraction, $this->realm);

    expect($client->supportsTools())->toBeFalse()
        ->and(fn () => $client->chatWithTools([ChatMessage::user('Hi')], []))->toThrow(ModelCapabilityMissing::class, 'tool_calling')
        ->and($this->fakeModels()->toolChatRequests())->toBe([])
        ->and(ModelCall::query()->count())->toBe(0);
});
