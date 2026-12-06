<?php

use App\Imports\ImportBatches;
use App\Imports\ImportMapping;
use App\Imports\Suggestion\MappingSuggester;
use App\Imports\Suggestion\MappingSuggestionSchema;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ModelRole;
use App\Models\ImportBatch;
use App\Models\ModelCall;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Storage::fake('local');
    $this->realm = Realm::factory()->create();
    $this->uploader = User::factory()->create();
    app(MembershipManager::class)->add($this->uploader, $this->realm, RealmRole::Contributor);
    suggesterNode('Person', 'person-bas', $this->realm, ['name' => 'Bas'], $this->uploader);
    suggesterNode('Collection', 'collection-vinyl', $this->realm, ['name' => 'Vinyl Collection'], $this->uploader);
    RealmMembership::where('user_id', $this->uploader->id)->where('realm_id', $this->realm->id)->update(['person_node_id' => 'person-bas']);
    $path = tempnam(sys_get_temp_dir(), 'suggester');
    copy(base_path('tests/Fixtures/imports/discogs-collection.csv'), $path);
    $this->batch = app(ImportBatches::class)->upload($this->uploader, $this->realm, new UploadedFile($path, 'discogs.csv', null, null, true), NoteVisibility::Shared);
});

/**
 * Put a shared node of the uploader into the test graph.
 *
 * @param array<string, mixed> $properties
 */
function suggesterNode(string $label, string $id, Realm $realm, array $properties, User $author): void
{
    test()->graph()->run(
        "CREATE (n:`{$label}` {id: \$id, realm_id: \$realmId}) SET n += \$properties
        CREATE (n)-[:MENTIONED_IN {realm_id: \$realmId, visibility: 'shared', author_id: \$authorId, valid_from: datetime('2010-01-01T00:00:00Z')}]->(:Note {id: 'note-' + \$id, realm_id: \$realmId})",
        ['id' => $id, 'realmId' => $realm->id, 'properties' => $properties, 'authorId' => $author->id],
    );
}

/**
 * A valid suggestion reply for the Discogs fixture, as the model would send it.
 */
function validSuggestionReply(): string
{
    return json_encode([
        'description' => 'Discogs vinyl collection export',
        'columns' => [
            ['header' => 'Artist', 'target' => 'Artist.name', 'reason' => 'Names the artist'],
            ['header' => 'Title', 'target' => 'Work.title', 'reason' => 'The release title'],
            ['header' => 'Label', 'target' => 'Organization.name', 'reason' => 'The record label'],
            ['header' => 'release_id', 'target' => 'Work.external_ids', 'source' => 'discogs', 'reason' => 'Discogs release id'],
            ['header' => 'Format', 'target' => 'Work.kind', 'reason' => 'The medium'],
            ['header' => 'Released', 'target' => 'Work.year', 'reason' => 'Release year'],
            ['header' => 'Rating', 'target' => 'skip', 'reason' => 'Fits nowhere'],
        ],
        'edges' => [
            ['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work'],
            ['type' => 'RELEASED', 'from' => 'Organization', 'to' => 'Work'],
        ],
        'fixed' => [
            ['label' => 'Collection', 'id' => 'collection-vinyl', 'name' => 'Vinyl Collection', 'type' => 'PART_OF', 'direction' => 'out', 'mapped' => 'Work'],
        ],
        'owner' => ['relation' => 'OWNS'],
    ]);
}

/**
 * Make an external provider's model the extraction default, straight in the table.
 */
function externalExtractionDefault(): void
{
    $provider = ModelProvider::query()->create([
        'name' => 'External',
        'driver' => 'openai_compatible',
        'base_url' => 'https://external.example',
        'enabled' => true,
        'data_location' => 'eu',
    ]);
    $model = ProviderModel::query()->create(['model_provider_id' => $provider->id, 'name' => 'external-chat', 'structured_output' => true, 'tool_calling' => true]);
    DB::table('model_role_defaults')->where('role', ModelRole::Extraction->value)->update(['provider_model_id' => $model->id]);
}

it('returns a mapping the one mapping validation accepts, with the description, a reason per mapped header and the owner', function () {
    $this->fakeModels()->replyWith(validSuggestionReply());

    $result = app(MappingSuggester::class)->suggest($this->batch);

    $suggestion = $result->suggestion;
    expect($result->failure)->toBeNull()
        ->and(ImportMapping::fromArray($suggestion['mapping'])->toArray())->toBe($suggestion['mapping'])
        ->and($suggestion['mapping']['columns']['release_id'])->toBe('Work.external_ids.discogs')
        ->and($suggestion['mapping']['constants'][0]['to'])->toBe(['label' => 'Collection', 'id' => 'collection-vinyl', 'name' => 'Vinyl Collection'])
        ->and($suggestion['description'])->toBe('Discogs vinyl collection export')
        ->and(array_keys($suggestion['reasons']))->toBe(['Artist', 'Title', 'Label', 'release_id', 'Format', 'Released'])
        ->and($suggestion['owner'])->toBe(['node_id' => 'person-bas', 'relation' => 'OWNS', 'label' => 'Work'])
        ->and($suggestion['dropped'])->toBe([]);
});

it('sends the sample, the candidates and the schema as format to the realm\'s extraction model', function () {
    $this->fakeModels()->replyWith(validSuggestionReply());

    app(MappingSuggester::class)->suggest($this->batch);

    $request = $this->fakeModels()->chatRequests()[0];
    $text = implode("\n", array_column($request['messages'], 'content'));
    expect($request['format'])->toBe(app(MappingSuggestionSchema::class)->schema())
        ->and($text)->toContain('release_id')->toContain('Aurora Vale')
        ->and($text)->toContain('person-bas')->toContain('collection-vinyl');
});

it('sends an invalid reply back once with the errors and uses a valid second reply', function (string $invalid, string $error) {
    $this->fakeModels()->replyWith($invalid, validSuggestionReply());

    $result = app(MappingSuggester::class)->suggest($this->batch);

    $retry = $this->fakeModels()->chatRequests()[1]['messages'];
    expect($this->fakeModels()->chatRequests())->toHaveCount(2)
        ->and($retry[2])->toBe(['role' => 'assistant', 'content' => $invalid])
        ->and($retry[3]['role'])->toBe('user')
        ->and($retry[3]['content'])->toContain($error)
        ->and($result->failure)->toBeNull()
        ->and($result->suggestion['description'])->toBe('Discogs vinyl collection export');
})->with([
    'schema violation' => ['{"columns": [], "edges": [], "fixed": [], "owner": null}', '$: missing required property "description"'],
    'truncated JSON' => ['{"description": "Discogs", "columns": [{"header": "Art', '$: not valid JSON'],
    'not JSON at all' => ['Sure! Here is the mapping:', '$: not valid JSON'],
    'no valid mapping left' => ['{"description": "x", "columns": [], "edges": [], "fixed": [], "owner": null}', 'Map at least one column.'],
]);

it('fails with "No suggestion could be made" and the errors after a second invalid reply', function (string $invalid, string $error) {
    $this->fakeModels()->replyWith($invalid, $invalid);

    $result = app(MappingSuggester::class)->suggest($this->batch);

    expect($result->suggestion)->toBeNull()
        ->and($result->failure)->toStartWith('No suggestion could be made')->toContain($error)
        ->and($this->fakeModels()->chatRequests())->toHaveCount(2);
})->with([
    'schema violation' => ['{"description": "x", "columns": "Artist", "edges": [], "fixed": [], "owner": null}', '$.columns: must be of type array'],
    'truncated JSON' => ['{"description": "x", "columns": [', '$: not valid JSON'],
]);

it('fails with the reason and no call when the realm has no extraction model', function () {
    ModelRoleDefault::query()->where('role', ModelRole::Extraction)->delete();

    $result = app(MappingSuggester::class)->suggest($this->batch);

    expect($result->suggestion)->toBeNull()
        ->and($result->failure)->toBe('No enabled model is configured for the extraction role.')
        ->and($this->fakeModels()->chatRequests())->toBe([]);
});

it('fails with the reason and sends nothing when a local-only realm resolves to an external provider', function () {
    Http::fake();
    externalExtractionDefault();
    DB::table('realms')->where('id', $this->realm->id)->update(['local_models_only' => true]);

    $result = app(MappingSuggester::class)->suggest($this->batch->fresh());

    expect($result->suggestion)->toBeNull()
        ->and($result->failure)->toContain('only allows local models')
        ->and($this->fakeModels()->chatRequests())->toBe([])
        ->and(ModelCall::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('fails with the reason and throws nothing on a timeout or an HTTP error', function (Throwable $failure, string $reason) {
    $this->fakeModels()->failWith($failure);

    $result = app(MappingSuggester::class)->suggest($this->batch);

    expect($result->suggestion)->toBeNull()->and($result->failure)->toContain($reason);
})->with([
    'timeout' => [new ModelTimeout('The model did not answer in time.'), 'The model did not answer in time.'],
    'HTTP error' => [new ModelHttpError(502, 'Bad gateway'), 'Model provider answered HTTP 502.'],
]);

it('logs every model call of a suggestion as a model call with role extraction', function () {
    $this->fakeModels()->replyWith('not JSON', validSuggestionReply());

    app(MappingSuggester::class)->suggest($this->batch);

    expect(ModelCall::query()->count())->toBe(2)
        ->and(ModelCall::query()->pluck('role')->map(fn (mixed $role): string => $role instanceof ModelRole ? $role->value : (string) $role)->unique()->all())->toBe(['extraction'])
        ->and(ModelCall::query()->pluck('realm_id')->unique()->all())->toBe([$this->realm->id]);
});
