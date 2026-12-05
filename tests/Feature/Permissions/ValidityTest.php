<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\Neo4jConnection;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Permissions\CypherCondition;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Write one `Person LIKES Artist` edge per period, keyed by name, each from its own note and with its own artist.
 *
 * @param array<string, array{0: string, 1: string|null}> $periods valid_from and valid_to per name
 */
function writePeriods(array $periods): Realm
{
    $realm = Realm::factory()->create();
    $author = User::factory()->create();

    foreach ($periods as $name => [$from, $to]) {
        $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id]);
        app(GraphWriter::class)->write(new GraphWrite(
            realmId: $realm->id,
            provenance: new Provenance(
                authorId: $author->id,
                visibility: $note->visibility,
                sourceNoteId: $note->id,
                validFrom: CarbonImmutable::parse($from),
                validTo: $to === null ? null : CarbonImmutable::parse($to),
            ),
            nodes: [new NodeWrite('Person', 'bas', ['name' => 'Bas']), new NodeWrite('Artist', $name, ['name' => $name])],
            edges: [new EdgeWrite('LIKES', 'bas', $name)],
        ));
    }

    return $realm;
}

/**
 * The names of the artists whose LIKES edge passes the condition, sorted.
 *
 * @return list<string>
 */
function edgesPassing(CypherCondition $condition): array
{
    $rows = app(Neo4jConnection::class)->client()->run(
        "MATCH ()-[r:LIKES]->(a:Artist) WHERE {$condition->where} RETURN a.id AS id",
        $condition->parameters,
    );

    return collect($rows)->map(fn ($row) => $row->get('id'))->sort()->values()->all();
}

/**
 * Periods around 2020: closed in 2015, closed in 2021, open since 2018, starting in 2030, open since 2010.
 *
 * @return array<string, array{0: string, 1: string|null}>
 */
function periodsAround2020(): array
{
    return [
        'closed-early' => ['2010-01-01', '2015-01-01'],
        'closed-later' => ['2019-01-01', '2021-01-01'],
        'open-recent' => ['2018-01-01', null],
        'future' => ['2030-01-01', null],
        'open-old' => ['2010-01-01', null],
    ];
}

it('lets through the edges valid at a moment, with the end exclusive', function () {
    writePeriods(periodsAround2020());

    expect(edgesPassing(Validity::at(CarbonImmutable::parse('2020-06-01'))->cypher('r')))
        ->toBe(['closed-later', 'open-old', 'open-recent'])
        ->and(edgesPassing(Validity::at(CarbonImmutable::parse('2021-01-01'))->cypher('r')))
        ->toBe(['open-old', 'open-recent']);
});

it('lets through only the open edges that have started by default', function () {
    writePeriods(periodsAround2020());

    expect(edgesPassing(Validity::now()->cypher('r')))->toBe(['open-old', 'open-recent']);
});

it('lets through the edges that overlap a period', function () {
    writePeriods(periodsAround2020());

    expect(edgesPassing(Validity::between(CarbonImmutable::parse('2014-01-01'), CarbonImmutable::parse('2018-06-01'))->cypher('r')))
        ->toBe(['closed-early', 'open-old', 'open-recent']);
});

it('holds for a node without validity', function (Validity $validity) {
    writePeriods(periodsAround2020());
    $condition = $validity->cypher('n');

    $rows = app(Neo4jConnection::class)->client()->run(
        "MATCH (n:Person) WHERE {$condition->where} RETURN count(n) AS total",
        $condition->parameters,
    );

    expect($rows->first()->get('total'))->toBe(1);
})->with([
    'now' => fn () => Validity::now(),
    'a moment' => fn () => Validity::at(CarbonImmutable::parse('1990-01-01')),
    'a period' => fn () => Validity::between(CarbonImmutable::parse('1990-01-01'), CarbonImmutable::parse('1991-01-01')),
]);

it('refuses a period that ends before it starts', function () {
    Validity::between(CarbonImmutable::parse('2020-01-01'), CarbonImmutable::parse('2019-01-01'));
})->throws(InvalidArgumentException::class);

it('refuses an alias that is not a plain identifier', function () {
    Validity::now()->cypher('r) OR (true');
})->throws(InvalidArgumentException::class);

it('hides a closed edge from the permission filter now and shows it at a date before its end', function () {
    $realm = writePeriods(['closed' => ['2010-01-01', '2015-01-01'], 'open' => ['2010-01-01', null]]);
    $admin = User::factory()->create(['is_global_admin' => true]);
    $filter = app(PermissionFilter::class);

    expect(edgesPassing($filter->cypher($admin, $realm, 'r')))->toBe(['open'])
        ->and(edgesPassing($filter->cypher($admin, $realm, 'r', Validity::at(CarbonImmutable::parse('2012-01-01')))))
        ->toBe(['closed', 'open']);
});

it('shows a node only through an edge valid at the asked moment, a closed fact keeping it visible through its open mention', function () {
    $realm = writePeriods(['closed' => ['2010-01-01', '2015-01-01'], 'open' => ['2010-01-01', null]]);
    $reader = User::factory()->create();
    app(MembershipManager::class)->add($reader, $realm, RealmRole::ReaderAll);
    $filter = app(PermissionFilter::class);
    $artists = function (CypherCondition $condition): array {
        $rows = app(Neo4jConnection::class)->client()->run(
            "MATCH (n:Artist) WHERE {$condition->where} RETURN n.id AS id",
            $condition->parameters,
        );

        return collect($rows)->map(fn ($row) => $row->get('id'))->sort()->values()->all();
    };

    expect($artists($filter->visibleNode($reader, $realm, 'n', Validity::at(CarbonImmutable::parse('2005-01-01')))))->toBe([])
        ->and($artists($filter->visibleNode($reader, $realm, 'n', Validity::at(CarbonImmutable::parse('2012-01-01')))))
        ->toBe(['closed', 'open'])
        ->and($artists($filter->visibleNode($reader, $realm, 'n')))->toBe(['closed', 'open']);
});
