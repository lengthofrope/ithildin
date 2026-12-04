<?php

use App\ModelProviders\ModelRole;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\Note;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * A second embeddings model on its own provider.
 */
function secondEmbeddingModel(): ProviderModel
{
    $provider = ModelProvider::create(['name' => 'Other', 'driver' => 'ollama', 'base_url' => 'http://other:11434', 'enabled' => true, 'data_location' => 'local']);

    return ProviderModel::create(['model_provider_id' => $provider->id, 'name' => 'other-embed', 'embeddings' => true, 'dimensions' => 16]);
}

it('re-embeds the notes of the realms that resolve to the model and reports the count per realm', function () {
    $new = secondEmbeddingModel();
    $default = ModelRoleDefault::where('role', ModelRole::Embeddings)->sole()->providerModel;
    [$onNew, $onDefault] = [Realm::factory()->create(['name' => 'Switched']), Realm::factory()->create(['name' => 'Untouched'])];
    RealmModelSetting::create(['realm_id' => $onNew->id, 'role' => ModelRole::Embeddings, 'provider_model_id' => $new->id]);
    Note::factory()->count(2)->create(['realm_id' => $onNew->id]);
    Note::factory()->create(['realm_id' => $onDefault->id]);
    $this->artisan('ithildin:rebuild-notes')->assertSuccessful();

    $this->artisan('ithildin:reembed', ['model' => 'other-embed'])
        ->expectsOutputToContain('Switched: 2')
        ->doesntExpectOutputToContain('Untouched')
        ->assertSuccessful();

    $models = $this->graph()->run('MATCH (k:NoteChunk) RETURN k.realm_id AS realm, k.embedding_model_id AS model');
    foreach ($models as $row) {
        expect($row->get('model'))->toBe($row->get('realm') === $onNew->id ? $new->id : $default->id);
    }
});

it('moves every realm on the default to a new default model', function () {
    $new = secondEmbeddingModel();
    $realm = Realm::factory()->create();
    Note::factory()->create(['realm_id' => $realm->id]);
    $this->artisan('ithildin:rebuild-notes')->assertSuccessful();
    ModelRoleDefault::where('role', ModelRole::Embeddings)->update(['provider_model_id' => $new->id]);

    $this->artisan('ithildin:reembed', ['model' => (string) $new->id])->assertSuccessful();

    expect($this->graph()->run('MATCH (k:NoteChunk) RETURN DISTINCT k.embedding_model_id AS m')->first()->get('m'))->toBe($new->id);
});

it('fails for an unknown model', function () {
    $this->artisan('ithildin:reembed', ['model' => 'nope'])->assertFailed();
});

it('reports no realm when none resolves to the model', function () {
    secondEmbeddingModel();
    Note::factory()->create();

    $this->artisan('ithildin:reembed', ['model' => 'other-embed'])->expectsOutputToContain('No realm')->assertSuccessful();
});
