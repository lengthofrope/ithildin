<?php

use App\Imports\ImportBatches;
use App\Imports\ImportMapping;
use App\Imports\ImportProposer;
use App\Imports\ImportRowStatus;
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
    $this->user = User::factory()->create();
    $this->realm = proposerRealm($this->user);
});

/**
 * A realm the user contributes to.
 */
function proposerRealm(User $user): Realm
{
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);

    return $realm;
}

/**
 * Upload CSV contents as a batch of the realm.
 */
function proposerBatch(string $contents, Realm $realm, User $user): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'proposer');
    file_put_contents($path, $contents);

    return app(ImportBatches::class)->upload($user, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);
}

/**
 * The record mapping: artist made work, work part of a fixed collection, artists checked by hand.
 */
function proposerMapping(): ImportMapping
{
    return ImportMapping::fromArray([
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'Year' => 'Work.year', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'constants' => [['type' => 'PART_OF', 'from' => 'Work', 'to' => ['label' => 'Collection', 'name' => 'Vinyl collection']]],
        'check_labels' => ['Artist'],
    ]);
}

/**
 * The proposals of the batch in row order with every node id replaced by its key, so proposals of different realms compare.
 *
 * @return list<array<string, mixed>>
 */
function proposalsByKey(ImportBatch $batch): array
{
    return $batch->rows()->orderBy('row_number')->get()->map(function ($row) {
        $proposal = $row->proposal;
        $keys = array_column($proposal['nodes'], 'key', 'id');
        $proposal['nodes'] = array_map(fn (array $node) => array_diff_key($node, ['id' => true]), $proposal['nodes']);
        $proposal['edges'] = array_map(fn (array $edge) => [...$edge, 'from' => $keys[$edge['from']], 'to' => $keys[$edge['to']]], $proposal['edges']);

        return $proposal;
    })->all();
}

it('turns a row into a proposal of nodes and edges from the mapping', function () {
    $batch = proposerBatch("Artist,Title,Year,release_id\nNova,Night Signals,1977,100007\n", $this->realm, $this->user);

    app(ImportProposer::class)->propose($batch, proposerMapping());

    $row = $batch->rows()->first();
    $nodes = collect($row->proposal['nodes'])->keyBy('label');

    expect($row->status)->toBe(ImportRowStatus::Proposed)
        ->and($row->external_id)->toBe('discogs:100007')
        ->and($nodes->keys()->all())->toBe(['Artist', 'Work', 'Collection'])
        ->and($nodes['Artist'])->toMatchArray(['properties' => ['name' => 'Nova'], 'match' => 'new', 'candidates' => [], 'check' => true])
        ->and($nodes['Work'])->toMatchArray(['properties' => ['title' => 'Night Signals', 'year' => '1977', 'external_ids' => ['discogs:100007']], 'match' => 'new', 'check' => false])
        ->and($nodes['Collection'])->toMatchArray(['properties' => ['name' => 'Vinyl collection'], 'match' => 'new', 'check' => false])
        ->and($row->proposal['edges'])->toBe([
            ['type' => 'MADE', 'from' => $nodes['Artist']['id'], 'to' => $nodes['Work']['id']],
            ['type' => 'PART_OF', 'from' => $nodes['Work']['id'], 'to' => $nodes['Collection']['id']],
        ]);
});

it('derives node ids as uuid v5 from realm, label and normalised identity', function () {
    $batch = proposerBatch("Artist,Title,Year,release_id\nNova,Night Signals,1977,100007\n", $this->realm, $this->user);

    app(ImportProposer::class)->propose($batch, proposerMapping());
    app(ImportProposer::class)->propose($batch->fresh(), proposerMapping());

    $nodes = collect($batch->rows()->first()->proposal['nodes'])->keyBy('label');

    expect($nodes['Artist']['id'])->toBe(ImportProposer::nodeId($this->realm->id, 'Artist', 'name:nova'))
        ->and($nodes['Artist']['key'])->toBe('Artist|name:nova')
        ->and($nodes['Work']['id'])->toBe(ImportProposer::nodeId($this->realm->id, 'Work', 'discogs:100007'))
        ->and($nodes['Artist']['id'])->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
});

it('gives the same file in two empty realms identical proposals apart from the realm', function () {
    $csv = "Artist,Title,Year,release_id\nNova,Night Signals,1977,100007\nSigur Rós,Ágætis byrjun,1999,\n";
    $first = proposerBatch($csv, $this->realm, $this->user);
    $second = proposerBatch($csv, proposerRealm($this->user), $this->user);

    app(ImportProposer::class)->propose($first, proposerMapping());
    app(ImportProposer::class)->propose($second, proposerMapping());

    $firstIds = array_column($first->rows()->first()->proposal['nodes'], 'id');
    $secondIds = array_column($second->rows()->first()->proposal['nodes'], 'id');

    expect(proposalsByKey($first))->toBe(proposalsByKey($second))
        ->and(array_intersect($firstIds, $secondIds))->toBe([]);
});

it('uses the id of the matched node', function () {
    $this->graph()->run("CREATE (:Artist {id: 'artist-nova', realm_id: \$realmId, name: 'NOVA'})", ['realmId' => $this->realm->id]);
    $this->mentionBareNodes();
    $batch = proposerBatch("Artist,Title,Year,release_id\nNova,Night Signals,1977,100007\n", $this->realm, $this->user);

    app(ImportProposer::class)->propose($batch, proposerMapping());

    $artist = collect($batch->rows()->first()->proposal['nodes'])->firstWhere('label', 'Artist');

    expect($artist)->toMatchArray(['id' => 'artist-nova', 'match' => 'matched', 'check' => false])
        ->and($artist['candidates'][0]['id'])->toBe('artist-nova');
});

it('keeps the derived id and lists the candidates of a conflict', function () {
    $this->graph()->run("CREATE (:Artist {id: 'nova-1', realm_id: \$realmId, name: 'Nova'}), (:Artist {id: 'nova-2', realm_id: \$realmId, name: 'Nova'})", ['realmId' => $this->realm->id]);
    $this->mentionBareNodes();
    $batch = proposerBatch("Artist,Title,Year,release_id\nNova,Night Signals,1977,100007\n", $this->realm, $this->user);

    app(ImportProposer::class)->propose($batch, proposerMapping());

    $artist = collect($batch->rows()->first()->proposal['nodes'])->firstWhere('label', 'Artist');

    expect($artist['match'])->toBe('conflict')
        ->and($artist['id'])->toBe(ImportProposer::nodeId($this->realm->id, 'Artist', 'name:nova'))
        ->and(array_column($artist['candidates'], 'id'))->toBe(['nova-1', 'nova-2']);
});

it('proposes one node for the same entity in several rows', function () {
    $batch = proposerBatch("Artist,Title,Year,release_id\nNova,Night Signals,1977,100007\n nova ,Daybreak Tapes,1993,100023\n", $this->realm, $this->user);

    $summary = app(ImportProposer::class)->propose($batch, proposerMapping());

    $artists = $batch->rows()->orderBy('row_number')->get()
        ->map(fn ($row) => collect($row->proposal['nodes'])->firstWhere('label', 'Artist')['id']);

    expect($artists->unique())->toHaveCount(1)
        ->and($summary->toArray())->toBe(['new' => 4, 'matched' => 0, 'conflict' => 0, 'duplicate' => 0, 'skipped' => 0]);
});

it('stores the summary on the batch and counts processed rows', function () {
    $batch = proposerBatch("Artist,Title,Year,release_id\nNova,Night Signals,1977,100007\nNova,Daybreak Tapes,1993,100023\n", $this->realm, $this->user);

    app(ImportProposer::class)->propose($batch, proposerMapping());

    expect($batch->fresh()->counts)->toBe(['new' => 4, 'matched' => 0, 'conflict' => 0, 'duplicate' => 0, 'skipped' => 0])
        ->and($batch->fresh()->processed_rows)->toBe(2);
});

/**
 * Upload the CSV as an earlier batch of the realm whose rows have the given status and external ids as the proposer sets them.
 */
function earlierBatch(string $csv, Realm $realm, User $user, ImportRowStatus $status, ?string $externalId = null): ImportBatch
{
    $batch = proposerBatch($csv, $realm, $user);
    $batch->rows()->update(['status' => $status->value, 'external_id' => $externalId]);

    return $batch;
}

it('skips a row missing a mapped identifying value with a reason', function () {
    $batch = proposerBatch("Artist,Title,Year,release_id\nNova,,1977,100007\nNova,Night Signals,1977,100008\n", $this->realm, $this->user);

    $summary = app(ImportProposer::class)->propose($batch, proposerMapping());

    $skipped = $batch->rows()->orderBy('row_number')->first();

    expect($skipped->status)->toBe(ImportRowStatus::Skipped)
        ->and($skipped->proposal)->toBe(['reason' => 'Column Title (Work.title) is empty.'])
        ->and($summary->toArray())->toBe(['new' => 3, 'matched' => 0, 'conflict' => 0, 'duplicate' => 0, 'skipped' => 1]);
});

it('marks a row duplicate whose external id belongs to an approved row of the realm', function () {
    earlierBatch("Artist,Title,Year,release_id\nNova,Old title,1977,100007\n", $this->realm, $this->user, ImportRowStatus::Written, 'discogs:100007');
    $batch = proposerBatch("Artist,Title,Year,release_id\nNova,Night Signals,1977,100007\n", $this->realm, $this->user);

    $summary = app(ImportProposer::class)->propose($batch, proposerMapping());

    $row = $batch->rows()->first();

    expect($row->status)->toBe(ImportRowStatus::Duplicate)
        ->and($row->external_id)->toBe('discogs:100007')
        ->and($row->proposal)->toHaveKey('duplicate_of')
        ->and($summary->toArray())->toBe(['new' => 0, 'matched' => 0, 'conflict' => 0, 'duplicate' => 1, 'skipped' => 0]);
});

it('marks a row without external id duplicate by its row hash', function () {
    $csv = "Artist,Title,Year,release_id\nNova,Night Signals,1977,\n";
    earlierBatch($csv, $this->realm, $this->user, ImportRowStatus::Written);
    $batch = proposerBatch($csv, $this->realm, $this->user);

    app(ImportProposer::class)->propose($batch, proposerMapping());

    expect($batch->rows()->first()->status)->toBe(ImportRowStatus::Duplicate);
});

it('marks the repeat of an earlier row of the same batch duplicate', function () {
    $batch = proposerBatch("Artist,Title,Year,release_id\nNova,Night Signals,1977,100007\nNova,Night Signals (repress),1977,100007\n", $this->realm, $this->user);

    app(ImportProposer::class)->propose($batch, proposerMapping());

    $statuses = $batch->rows()->orderBy('row_number')->pluck('status')->all();

    expect($statuses)->toBe([ImportRowStatus::Proposed, ImportRowStatus::Duplicate]);
});

it('does not count rows of other realms, undone rows or unapproved rows as imported', function (string $case) {
    $csv = "Artist,Title,Year,release_id\nNova,Night Signals,1977,100007\n";
    match ($case) {
        'other realm' => earlierBatch($csv, proposerRealm($this->user), $this->user, ImportRowStatus::Written, 'discogs:100007'),
        'undone' => earlierBatch($csv, $this->realm, $this->user, ImportRowStatus::Undone, 'discogs:100007'),
        'proposed' => earlierBatch($csv, $this->realm, $this->user, ImportRowStatus::Proposed, 'discogs:100007'),
    };
    $batch = proposerBatch($csv, $this->realm, $this->user);

    app(ImportProposer::class)->propose($batch, proposerMapping());

    expect($batch->rows()->first()->status)->toBe(ImportRowStatus::Proposed);
})->with(['other realm', 'undone', 'proposed']);

it('does not mark rows duplicate that only share the external id of another label', function () {
    $mapping = ImportMapping::fromArray([
        'columns' => ['artist_id' => 'Artist.external_ids.discogs', 'Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
    ]);
    $batch = proposerBatch("artist_id,Artist,Title,release_id\n501,Nova,Night Signals,100007\n501,Nova,Daybreak Tapes,100023\n", $this->realm, $this->user);

    app(ImportProposer::class)->propose($batch, $mapping);

    $rows = $batch->rows()->orderBy('row_number')->get();

    expect($rows->pluck('status')->all())->toBe([ImportRowStatus::Proposed, ImportRowStatus::Proposed])
        ->and($rows->pluck('external_id')->all())->toBe(['discogs:501|discogs:100007', 'discogs:501|discogs:100023']);
});

/**
 * The record mapping with the artist's Discogs id, optionally with constant edges.
 *
 * @param list<array<string, mixed>> $constants
 */
function artistIdMapping(array $constants = []): ImportMapping
{
    return ImportMapping::fromArray([
        'columns' => ['artist_id' => 'Artist.external_ids.discogs', 'Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'constants' => $constants,
    ]);
}

/**
 * The proposed nodes of the given label per row, in row order.
 *
 * @return list<array<string, mixed>>
 */
function proposedNodes(ImportBatch $batch, string $label): array
{
    return $batch->rows()->orderBy('row_number')->get()
        ->map(fn ($row) => collect($row->proposal['nodes'])->firstWhere('label', $label))
        ->all();
}

it('joins a name-only entity onto the one in-batch entity of that name with external ids, in either row order', function (string $csv) {
    $batch = proposerBatch($csv, $this->realm, $this->user);

    $summary = app(ImportProposer::class)->propose($batch, artistIdMapping());

    $artists = proposedNodes($batch, 'Artist');

    expect(array_unique(array_column($artists, 'id')))->toBe([ImportProposer::nodeId($this->realm->id, 'Artist', 'discogs:501')])
        ->and(array_unique(array_column($artists, 'key')))->toBe(['Artist|discogs:501'])
        ->and(array_column(array_column($artists, 'properties'), 'external_ids'))->toBe([['discogs:501'], ['discogs:501']])
        ->and($summary->toArray())->toBe(['new' => 3, 'matched' => 0, 'conflict' => 0, 'duplicate' => 0, 'skipped' => 0]);
})->with([
    'external row first' => "artist_id,Artist,Title,release_id\n501,Nova,Night Signals,100007\n,NOVA,Daybreak Tapes,100023\n",
    'name-only row first' => "artist_id,Artist,Title,release_id\n,NOVA,Daybreak Tapes,100023\n501,Nova,Night Signals,100007\n",
]);

it('marks a name-only entity a conflict listing the in-batch entities when two of that name have external ids', function () {
    $batch = proposerBatch("artist_id,Artist,Title,release_id\n,Nova,Daybreak Tapes,100023\n502,Nova,Night Signals,100007\n501,Nova,Lunar Static,100031\n", $this->realm, $this->user);

    $summary = app(ImportProposer::class)->propose($batch, artistIdMapping());

    $artists = proposedNodes($batch, 'Artist');

    expect($artists[0])->toMatchArray([
        'key' => 'Artist|name:nova',
        'id' => ImportProposer::nodeId($this->realm->id, 'Artist', 'name:nova'),
        'match' => 'conflict',
        'check' => false,
        'candidates' => [
            ['id' => ImportProposer::nodeId($this->realm->id, 'Artist', 'discogs:501'), 'name' => 'Nova', 'aliases' => [], 'external_ids' => ['discogs:501'], 'in_batch' => true],
            ['id' => ImportProposer::nodeId($this->realm->id, 'Artist', 'discogs:502'), 'name' => 'Nova', 'aliases' => [], 'external_ids' => ['discogs:502'], 'in_batch' => true],
        ],
    ])
        ->and(array_column(array_slice($artists, 1), 'match'))->toBe(['new', 'new'])
        ->and($summary->toArray())->toBe(['new' => 5, 'matched' => 0, 'conflict' => 1, 'duplicate' => 0, 'skipped' => 0]);
});

it('joins a fixed constant end onto the in-batch entity of that name with external ids', function () {
    $mapping = artistIdMapping([['type' => 'APPEARS_IN', 'from' => ['label' => 'Artist', 'name' => 'Nova'], 'to' => 'Work']]);
    $batch = proposerBatch("artist_id,Artist,Title,release_id\n501,Nova,Night Signals,100007\n", $this->realm, $this->user);

    app(ImportProposer::class)->propose($batch, $mapping);

    $proposal = $batch->rows()->first()->proposal;
    $novaId = ImportProposer::nodeId($this->realm->id, 'Artist', 'discogs:501');

    expect(collect($proposal['nodes'])->where('label', 'Artist')->pluck('id')->all())->toBe([$novaId])
        ->and(array_column($proposal['edges'], 'from'))->toBe([$novaId, $novaId]);
});

it('gives a file with a joined name-only entity identical proposals in two empty realms', function () {
    $csv = "artist_id,Artist,Title,release_id\n,NOVA,Daybreak Tapes,100023\n501,Nova,Night Signals,100007\n";
    $first = proposerBatch($csv, $this->realm, $this->user);
    $second = proposerBatch($csv, proposerRealm($this->user), $this->user);

    app(ImportProposer::class)->propose($first, artistIdMapping());
    app(ImportProposer::class)->propose($second, artistIdMapping());

    expect(proposalsByKey($first))->toBe(proposalsByKey($second))
        ->and(array_unique(array_column(proposedNodes($first, 'Artist'), 'key')))->toBe(['Artist|discogs:501']);
});
