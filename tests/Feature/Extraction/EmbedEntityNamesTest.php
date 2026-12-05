<?php

use App\Extraction\EmbedEntityNames;
use App\Graph\EdgeWrite;
use App\Graph\GraphRebuilder;
use App\Graph\GraphSchema;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\ManualEntry;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\Note;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create();
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
});

/**
 * Write `Person LIKES Work` in the realm from a shared note of the author, through the graph write path.
 */
function embedNamesFact(Realm $realm, User $author, array $person, array $work): void
{
    $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id, 'visibility' => NoteVisibility::Shared]);
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $realm->id,
        provenance: new Provenance(authorId: $author->id, visibility: NoteVisibility::Shared, sourceNoteId: $note->id),
        nodes: [new NodeWrite('Person', $person['id'], $person['properties']), new NodeWrite('Work', $work['id'], $work['properties'])],
        edges: [new EdgeWrite('LIKES', $person['id'], $work['id'])],
    ));
}

/**
 * The name embedding properties of a node.
 *
 * @return array{text: string|null, model: int|null, dimensions: int}
 */
function nameEmbeddingOf(string $id): array
{
    $row = test()->graph()->run(
        'MATCH (n {id: $id}) RETURN n.name_embedding_text AS text, n.name_embedding_model_id AS model, size(coalesce(n.name_embedding, [])) AS dimensions',
        ['id' => $id],
    )->first();

    return ['text' => $row->get('text'), 'model' => $row->get('model'), 'dimensions' => $row->get('dimensions')];
}

/**
 * The texts of the document embedding requests made so far.
 *
 * @return list<string>
 */
function embeddedNameTexts(): array
{
    return collect(test()->fakeModels()->embedRequests())
        ->filter(fn (array $request) => $request['purpose'] === EmbeddingPurpose::Document)
        ->flatMap(fn (array $request) => $request['inputs'])
        ->values()
        ->all();
}

it('embeds the name and aliases of every entity node after a graph write, with the realm\'s model', function () {
    embedNamesFact($this->realm, $this->author, ['id' => 'person-jan', 'properties' => ['name' => 'Jan', 'aliases' => ['dad', 'Pa']]], ['id' => 'work-dune', 'properties' => ['title' => 'Dune']]);
    $model = app(ModelClientFactory::class)->embeddings($this->realm)->model();

    expect(nameEmbeddingOf('person-jan'))->toBe(['text' => 'Jan, dad, Pa', 'model' => $model->id, 'dimensions' => (int) $model->dimensions])
        ->and(nameEmbeddingOf('work-dune'))->toBe(['text' => 'Dune', 'model' => $model->id, 'dimensions' => (int) $model->dimensions])
        ->and($this->graph()->run('MATCH (n:Note) WHERE n.name_embedding IS NOT NULL RETURN count(n) AS n')->first()->get('n'))->toBe(0);
});

it('embeds only nodes whose text changed since their last embedding', function () {
    embedNamesFact($this->realm, $this->author, ['id' => 'person-jan', 'properties' => ['name' => 'Jan']], ['id' => 'work-dune', 'properties' => ['title' => 'Dune']]);
    embedNamesFact($this->realm, $this->author, ['id' => 'person-jan', 'properties' => ['name' => 'Jan', 'aliases' => ['dad']]], ['id' => 'work-dune', 'properties' => ['title' => 'Dune']]);

    expect(embeddedNameTexts())->toEqualCanonicalizing(['Jan', 'Dune', 'Jan, dad'])
        ->and(app()->call([new EmbedEntityNames($this->realm->id), 'handle']))->toBe(0);
});

it('embeds the realm\'s nodes again after its embeddings model changed', function () {
    embedNamesFact($this->realm, $this->author, ['id' => 'person-jan', 'properties' => ['name' => 'Jan']], ['id' => 'work-dune', 'properties' => ['title' => 'Dune']]);
    $provider = ModelProvider::create(['name' => 'Other', 'driver' => 'ollama', 'base_url' => 'http://other:11434', 'enabled' => true, 'data_location' => 'local']);
    $other = ProviderModel::create(['model_provider_id' => $provider->id, 'name' => 'other-embed', 'embeddings' => true, 'dimensions' => 16]);
    RealmModelSetting::create(['realm_id' => $this->realm->id, 'role' => ModelRole::Embeddings, 'provider_model_id' => $other->id]);

    $embedded = app()->call([new EmbedEntityNames($this->realm->id), 'handle']);

    expect($embedded)->toBe(2)
        ->and(nameEmbeddingOf('person-jan'))->toBe(['text' => 'Jan', 'model' => $other->id, 'dimensions' => 16]);
});

it('leaves the nodes of other realms alone', function () {
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($this->author, $other, RealmRole::Contributor);
    embedNamesFact($other, $this->author, ['id' => 'person-eva', 'properties' => ['name' => 'Eva']], ['id' => 'work-solaris', 'properties' => ['title' => 'Solaris']]);
    $this->graph()->run('MATCH (n {realm_id: $realm}) REMOVE n.name_embedding, n.name_embedding_text, n.name_embedding_model_id', ['realm' => $other->id]);

    app()->call([new EmbedEntityNames($this->realm->id), 'handle']);

    expect(nameEmbeddingOf('person-eva')['text'])->toBeNull();
});

it('does nothing when the realm has no embeddings model', function () {
    ModelRoleDefault::query()->where('role', ModelRole::Embeddings)->delete();

    embedNamesFact($this->realm, $this->author, ['id' => 'person-jan', 'properties' => ['name' => 'Jan']], ['id' => 'work-dune', 'properties' => ['title' => 'Dune']]);

    expect(nameEmbeddingOf('person-jan')['text'])->toBeNull()
        ->and(app()->call([new EmbedEntityNames($this->realm->id), 'handle']))->toBe(0);
});

it('backfills the name embeddings of one realm or of every realm through the command', function () {
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($this->author, $other, RealmRole::Contributor);
    embedNamesFact($this->realm, $this->author, ['id' => 'person-jan', 'properties' => ['name' => 'Jan']], ['id' => 'work-dune', 'properties' => ['title' => 'Dune']]);
    embedNamesFact($other, $this->author, ['id' => 'person-eva', 'properties' => ['name' => 'Eva']], ['id' => 'work-solaris', 'properties' => ['title' => 'Solaris']]);
    $this->graph()->run('MATCH (n) REMOVE n.name_embedding, n.name_embedding_text, n.name_embedding_model_id');

    $this->artisan('ithildin:embed-entities', ['realm' => $this->realm->id])->assertSuccessful();

    expect(nameEmbeddingOf('person-jan')['text'])->toBe('Jan')
        ->and(nameEmbeddingOf('person-eva')['text'])->toBeNull();

    $this->artisan('ithildin:embed-entities')->assertSuccessful();

    expect(nameEmbeddingOf('person-eva')['text'])->toBe('Eva');
});

it('refuses to store a name embedding on a node of another realm', function () {
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($this->author, $other, RealmRole::Contributor);
    embedNamesFact($other, $this->author, ['id' => 'person-eva', 'properties' => ['name' => 'Eva']], ['id' => 'work-solaris', 'properties' => ['title' => 'Solaris']]);

    app(GraphWriter::class)->setNameEmbeddings($this->realm->id, 1, [['id' => 'person-eva', 'text' => 'Mallory', 'embedding' => [0.1, 0.2]]]);

    expect(nameEmbeddingOf('person-eva')['text'])->toBe('Eva');
});

it('embeds the names again after a graph rebuild', function () {
    $jan = app(ManualEntry::class)->addPerson($this->author, $this->realm, 'Jan', ['dad'])->payload['nodes'][0]['id'];

    app(GraphRebuilder::class)->rebuild($this->realm);

    expect(nameEmbeddingOf($jan)['text'])->toBe('Jan, dad');
});

it('queues one name embedding job per realm while one is waiting', function () {
    Queue::fake();
    $other = Realm::factory()->create();

    EmbedEntityNames::dispatch($this->realm->id);
    EmbedEntityNames::dispatch($this->realm->id);
    EmbedEntityNames::dispatch($other->id);

    Queue::assertPushed(EmbedEntityNames::class, 2);
    Queue::assertPushed(EmbedEntityNames::class, fn (EmbedEntityNames $job) => $job->realmId === $this->realm->id && $job->uniqueId() === (string) $this->realm->id && $job->uniqueFor === 3600);
});
