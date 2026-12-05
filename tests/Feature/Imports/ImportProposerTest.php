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
    $batch = proposerBatch("Artist,Title,Year,release_id\nNova,Night Signals,1977,100007\n", $this->realm, $this->user);

    app(ImportProposer::class)->propose($batch, proposerMapping());

    $artist = collect($batch->rows()->first()->proposal['nodes'])->firstWhere('label', 'Artist');

    expect($artist)->toMatchArray(['id' => 'artist-nova', 'match' => 'matched', 'check' => false])
        ->and($artist['candidates'][0]['id'])->toBe('artist-nova');
});

it('keeps the derived id and lists the candidates of a conflict', function () {
    $this->graph()->run("CREATE (:Artist {id: 'nova-1', realm_id: \$realmId, name: 'Nova'}), (:Artist {id: 'nova-2', realm_id: \$realmId, name: 'Nova'})", ['realmId' => $this->realm->id]);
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
