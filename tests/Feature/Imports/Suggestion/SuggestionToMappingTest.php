<?php

use App\Imports\ImportBatches;
use App\Imports\ImportMapping;
use App\Imports\InvalidImportMapping;
use App\Imports\Suggestion\SuggestionToMapping;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Storage::fake('local');
    $this->realm = Realm::factory()->create();
    $this->otherRealm = Realm::factory()->create();
    $this->uploader = User::factory()->create();
    $this->other = User::factory()->create();
    app(MembershipManager::class)->add($this->uploader, $this->realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($this->other, $this->realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($this->other, $this->otherRealm, RealmRole::Contributor);
    $this->batch = uploadConversionFixture($this->realm, $this->uploader);
    $this->person = ['id' => 'person-bas', 'label' => 'Person', 'name' => 'Bas'];
    conversionNode('Collection', 'collection-vinyl', $this->realm, ['name' => 'Vinyl Collection'], NoteVisibility::Shared, $this->uploader);
});

/**
 * Upload the Discogs collection fixture as a batch of the realm.
 */
function uploadConversionFixture(Realm $realm, User $user): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'convert');
    copy(base_path('tests/Fixtures/imports/discogs-collection.csv'), $path);

    return app(ImportBatches::class)->upload($user, $realm, new UploadedFile($path, 'discogs.csv', null, null, true), NoteVisibility::Shared);
}

/**
 * Put a node into the test graph, mentioned by a note of the given visibility and author.
 *
 * @param array<string, mixed> $properties
 */
function conversionNode(string $label, string $id, Realm $realm, array $properties, NoteVisibility $visibility, User $author): void
{
    test()->graph()->run(
        "CREATE (n:`{$label}` {id: \$id, realm_id: \$realmId}) SET n += \$properties
        CREATE (n)-[:MENTIONED_IN {realm_id: \$realmId, visibility: \$visibility, author_id: \$authorId, valid_from: datetime('2010-01-01T00:00:00Z')}]->(:Note {id: 'note-' + \$id, realm_id: \$realmId})",
        ['id' => $id, 'realmId' => $realm->id, 'properties' => $properties, 'visibility' => $visibility->value, 'authorId' => $author->id],
    );
}

/**
 * A schema-valid reply for the Discogs fixture, with the given parts replaced.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function discogsReply(array $overrides = []): array
{
    return [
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
        ...$overrides,
    ];
}

/**
 * Convert a reply for the test batch with the given linked person.
 *
 * @param array<string, mixed> $reply
 * @param array{id: string, label: string, name: string}|null $person
 * @return array<string, mixed>
 */
function convertReply(array $reply, ?array $person = null): array
{
    $batch = test()->batch;

    return app(SuggestionToMapping::class)->convert($batch, $reply, ['Catalog#', 'Artist', 'Title', 'Label', 'Format', 'Rating', 'Released', 'release_id'], $person);
}

it('converts a valid reply into a mapping the one mapping validation accepts', function () {
    $suggestion = convertReply(discogsReply(), $this->person);

    expect(ImportMapping::fromArray($suggestion['mapping'])->toArray())->toBe($suggestion['mapping'])
        ->and($suggestion['mapping']['columns'])->toBe([
            'Artist' => 'Artist.name',
            'Title' => 'Work.title',
            'Label' => 'Organization.name',
            'release_id' => 'Work.external_ids.discogs',
            'Format' => 'Work.kind',
            'Released' => 'Work.year',
        ])
        ->and($suggestion['mapping']['edges'])->toBe([
            ['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work'],
            ['type' => 'RELEASED', 'from' => 'Organization', 'to' => 'Work'],
        ])
        ->and($suggestion['mapping']['constants'])->toBe([
            ['type' => 'PART_OF', 'from' => 'Work', 'to' => ['label' => 'Collection', 'id' => 'collection-vinyl', 'name' => 'Vinyl Collection']],
        ])
        ->and($suggestion['description'])->toBe('Discogs vinyl collection export')
        ->and($suggestion['reasons'])->toBe([
            'Artist' => 'Names the artist',
            'Title' => 'The release title',
            'Label' => 'The record label',
            'release_id' => 'Discogs release id',
            'Format' => 'The medium',
            'Released' => 'Release year',
        ])
        ->and($suggestion['owner'])->toBe(['node_id' => 'person-bas', 'relation' => 'OWNS', 'label' => 'Work'])
        ->and($suggestion['new_fixed'])->toBe([])
        ->and($suggestion['dropped'])->toBe([])
        ->and($suggestion['preset_id'])->toBeNull();
});
