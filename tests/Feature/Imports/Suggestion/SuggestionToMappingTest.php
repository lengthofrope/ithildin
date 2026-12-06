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

/**
 * The discogs reply with one more column entry.
 *
 * @param array<string, mixed> $column
 * @return array<string, mixed>
 */
function discogsReplyWithColumn(array $column): array
{
    $reply = discogsReply();
    $reply['columns'][] = $column;

    return $reply;
}

it('drops a column with a reason and keeps the rest', function (array $column, string $reason) {
    $suggestion = convertReply(discogsReplyWithColumn($column), $this->person);

    expect($suggestion['dropped'])->toBe([['part' => "Column {$column['header']}", 'reason' => $reason]])
        ->and($suggestion['mapping']['columns'])->toHaveCount(6)
        ->and($suggestion['reasons'])->toHaveCount(6)
        ->and(ImportMapping::fromArray($suggestion['mapping'])->toArray())->toBe($suggestion['mapping']);
})->with([
    'unknown header' => [['header' => 'Barcode', 'target' => 'Work.title', 'reason' => 'x'], 'The file has no header "Barcode".'],
    'unknown label' => [['header' => 'Catalog#', 'target' => 'Record.catalog', 'reason' => 'x'], 'Unknown label "Record".'],
    'the Note label' => [['header' => 'Catalog#', 'target' => 'Note.text', 'reason' => 'x'], 'Unknown label "Note".'],
    'unknown property' => [['header' => 'Catalog#', 'target' => 'Work.catalog', 'reason' => 'x'], 'Work has no property "catalog".'],
    'unknown source' => [['header' => 'Catalog#', 'target' => 'Work.external_ids', 'source' => 'spotify', 'reason' => 'x'], 'Unknown external id source "spotify".'],
    'missing source' => [['header' => 'Catalog#', 'target' => 'Work.external_ids', 'reason' => 'x'], 'An external id column needs a source.'],
    'source on a plain property' => [['header' => 'Catalog#', 'target' => 'Work.aliases', 'source' => 'discogs', 'reason' => 'x'], 'Only an external id column takes a source.'],
    'target already mapped' => [['header' => 'Catalog#', 'target' => 'Work.title', 'reason' => 'x'], 'Work.title is already mapped from column Title.'],
    'header mapped twice' => [['header' => 'Title', 'target' => 'Work.aliases', 'reason' => 'x'], 'Column Title is already mapped.'],
]);

it('reads an empty source as no source', function (string $target, string $source) {
    $suggestion = convertReply(discogsReplyWithColumn(['header' => 'Catalog#', 'target' => $target, 'source' => $source, 'reason' => 'x']), $this->person);

    expect($suggestion['dropped'])->toBe([['part' => 'Column Catalog#', 'reason' => 'An external id column needs a source.']]);
})->with([
    'external id with an empty source' => ['Work.external_ids', ''],
    'external id with a blank source' => ['Work.external_ids', '  '],
]);

it('keeps a plain column whose source is empty', function () {
    $suggestion = convertReply(discogsReplyWithColumn(['header' => 'Catalog#', 'target' => 'Work.aliases', 'source' => '', 'reason' => 'x']), $this->person);

    expect($suggestion['dropped'])->toBe([])
        ->and($suggestion['mapping']['columns'])->toHaveKey('Catalog#', 'Work.aliases');
});

it('drops the columns of a label without a column for its naming property', function () {
    $suggestion = convertReply(discogsReplyWithColumn(['header' => 'Catalog#', 'target' => 'Genre.aliases', 'reason' => 'x']), $this->person);

    expect($suggestion['dropped'])->toBe([['part' => 'Column Catalog#', 'reason' => 'Genre has no column for its name.']])
        ->and($suggestion['mapping']['columns'])->not->toHaveKey('Catalog#');
});

it('drops an edge the ontology does not allow, or between labels that are not mapped', function (array $edge, string $reason) {
    $reply = discogsReply();
    $reply['edges'][] = $edge;

    $suggestion = convertReply($reply, $this->person);

    expect($suggestion['dropped'])->toBe([['part' => "Edge {$edge['from']} {$edge['type']} {$edge['to']}", 'reason' => $reason]])
        ->and($suggestion['mapping']['edges'])->toHaveCount(2);
})->with([
    'wrong direction' => [['type' => 'MADE', 'from' => 'Work', 'to' => 'Artist'], 'MADE does not run from Work to Artist.'],
    'unknown type' => [['type' => 'PRESSED', 'from' => 'Organization', 'to' => 'Work'], 'Unknown relationship type "PRESSED".'],
    'excluded type' => [['type' => 'SAME_AS', 'from' => 'Work', 'to' => 'Work'], 'Unknown relationship type "SAME_AS".'],
    'unmapped end' => [['type' => 'HAS_GENRE', 'from' => 'Work', 'to' => 'Genre'], 'Genre is not a mapped label.'],
]);

it('drops a fixed node whose id is not a visible node of that label, or whose relationship is not allowed', function (Closure $setUp, array $fixed, string $reason) {
    $setUp();
    $suggestion = convertReply(discogsReply(['fixed' => [$fixed]]), $this->person);

    expect($suggestion['dropped'])->toBe([['part' => "Fixed {$fixed['label']} {$fixed['name']}", 'reason' => $reason]])
        ->and($suggestion['mapping']['constants'])->toBe([]);
})->with([
    'unknown id' => [fn () => null, ['label' => 'Collection', 'id' => 'collection-gone', 'name' => 'Gone', 'type' => 'PART_OF', 'direction' => 'out', 'mapped' => 'Work'], 'Fixed Collection node collection-gone is not a visible Collection of this realm.'],
    'other realm' => [fn () => conversionNode('Collection', 'collection-other', test()->otherRealm, ['name' => 'Other'], NoteVisibility::Shared, test()->other), ['label' => 'Collection', 'id' => 'collection-other', 'name' => 'Other', 'type' => 'PART_OF', 'direction' => 'out', 'mapped' => 'Work'], 'Fixed Collection node collection-other is not a visible Collection of this realm.'],
    'private of someone else' => [fn () => conversionNode('Collection', 'collection-private', test()->realm, ['name' => 'Private'], NoteVisibility::Private, test()->other), ['label' => 'Collection', 'id' => 'collection-private', 'name' => 'Private', 'type' => 'PART_OF', 'direction' => 'out', 'mapped' => 'Work'], 'Fixed Collection node collection-private is not a visible Collection of this realm.'],
    'other label' => [fn () => null, ['label' => 'Genre', 'id' => 'collection-vinyl', 'name' => 'Vinyl Collection', 'type' => 'HAS_GENRE', 'direction' => 'out', 'mapped' => 'Work'], 'Fixed Genre node collection-vinyl is not a visible Genre of this realm.'],
    'wrong direction' => [fn () => null, ['label' => 'Collection', 'id' => 'collection-vinyl', 'name' => 'Vinyl Collection', 'type' => 'PART_OF', 'direction' => 'in', 'mapped' => 'Work'], 'PART_OF does not run from Collection to Work.'],
    'unknown label' => [fn () => null, ['label' => 'Shelf', 'name' => 'Top shelf', 'type' => 'PART_OF', 'direction' => 'out', 'mapped' => 'Work'], 'Unknown label "Shelf".'],
    'unmapped label' => [fn () => null, ['label' => 'Collection', 'name' => 'Vinyl', 'type' => 'PART_OF', 'direction' => 'out', 'mapped' => 'Event'], 'Event is not a mapped label.'],
    'blank name' => [fn () => null, ['label' => 'Collection', 'name' => '  ', 'type' => 'PART_OF', 'direction' => 'out', 'mapped' => 'Work'], 'The fixed Collection node needs a name.'],
    'node without a name' => [fn () => conversionNode('Collection', 'collection-nameless', test()->realm, ['owner' => 'Bas'], NoteVisibility::Shared, test()->uploader), ['label' => 'Collection', 'id' => 'collection-nameless', 'name' => 'Nameless', 'type' => 'PART_OF', 'direction' => 'out', 'mapped' => 'Work'], 'The fixed Collection node needs a name.'],
]);

it('drops an owner relation not allowed from Person to a mapped label, or without a linked person', function (?array $owner, ?array $person, string $reason) {
    $suggestion = convertReply(discogsReply(['owner' => $owner]), $person);

    expect($suggestion['dropped'])->toBe([['part' => 'Owner', 'reason' => $reason]])
        ->and($suggestion['owner'])->toBeNull()
        ->and($suggestion['mapping']['columns'])->toHaveCount(6);
})->with([
    'not from Person' => [['relation' => 'RELEASED'], ['id' => 'person-bas', 'label' => 'Person', 'name' => 'Bas'], 'RELEASED does not run from Person to a mapped label.'],
    'unknown relation' => [['relation' => 'HOARDS'], ['id' => 'person-bas', 'label' => 'Person', 'name' => 'Bas'], 'Unknown relationship type "HOARDS".'],
    'no linked person' => [['relation' => 'OWNS'], null, 'You have no linked person in this realm.'],
]);

it('drops a label that no edge or fixed node connects', function () {
    $reply = discogsReply();
    $reply['edges'] = [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']];

    $suggestion = convertReply($reply, $this->person);

    expect($suggestion['dropped'])->toBe([['part' => 'Column Label', 'reason' => 'Organization is not connected by any edge.']])
        ->and($suggestion['mapping']['columns'])->not->toHaveKey('Label');
});

it('refuses a reply of which no valid mapping is left', function () {
    expect(fn () => convertReply(discogsReply(['columns' => [['header' => 'Rating', 'target' => 'skip', 'reason' => 'x']]]), $this->person))
        ->toThrow(InvalidImportMapping::class, 'Map at least one column.');
});

it('takes a fixed node without id by name and lists it as new, and keeps id and name of a candidate', function () {
    $suggestion = convertReply(discogsReply(['fixed' => [
        ['label' => 'Organization', 'name' => 'Rough Trade', 'type' => 'RELEASED', 'direction' => 'in', 'mapped' => 'Work'],
        ['label' => 'Collection', 'id' => 'collection-vinyl', 'name' => 'Vinyl Collection', 'type' => 'PART_OF', 'direction' => 'out', 'mapped' => 'Work'],
        ['label' => 'Collection', 'id' => null, 'name' => 'Shelf', 'type' => 'PART_OF', 'direction' => 'out', 'mapped' => 'Work'],
    ]]), $this->person);

    expect($suggestion['mapping']['constants'])->toBe([
        ['type' => 'RELEASED', 'from' => ['label' => 'Organization', 'name' => 'Rough Trade'], 'to' => 'Work'],
        ['type' => 'PART_OF', 'from' => 'Work', 'to' => ['label' => 'Collection', 'id' => 'collection-vinyl', 'name' => 'Vinyl Collection']],
        ['type' => 'PART_OF', 'from' => 'Work', 'to' => ['label' => 'Collection', 'name' => 'Shelf']],
    ])->and($suggestion['new_fixed'])->toBe([0, 2])
        ->and($suggestion['dropped'])->toBe([]);
});
