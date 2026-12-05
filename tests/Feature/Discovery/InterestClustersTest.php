<?php

use App\Discovery\InterestClusters;
use App\Graph\Neo4jConnection;
use App\Models\InterestCluster;
use App\Models\Realm;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../Fixtures/discovery/clusters/scene.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create();
    $this->fixture = clusterFixture('two-groups');
});

/**
 * The member ids and interest ids of each cluster, in order.
 *
 * @param iterable<InterestCluster> $clusters
 * @return list<array{members: list<string>, interests: list<string>}>
 */
function clusterIds(iterable $clusters): array
{
    return collect($clusters)->map(fn (InterestCluster $cluster) => [
        'members' => array_column($cluster->members, 'id'),
        'interests' => array_column($cluster->interests, 'id'),
    ])->values()->all();
}

it('finds the two separated interest groups with their members and shared interests', function () {
    writeClusterFixture($this->fixture, $this->realm, $this->author);

    $clusters = app(InterestClusters::class)->compute($this->realm);

    expect(clusterIds($clusters))->toBe([
        [
            'members' => ['person-alex', 'person-robin', 'person-sam'],
            'interests' => ['activity-making-music', 'artist-boards', 'genre-ambient', 'work-juno-sessions'],
        ],
        [
            'members' => ['person-kim', 'person-lou', 'person-noor'],
            'interests' => ['artist-villeneuve', 'genre-science-fiction', 'work-arrival', 'work-severance'],
        ],
    ]);
});

it('stores the clusters for the realm with names, labels and the basis edges', function () {
    writeClusterFixture($this->fixture, $this->realm, $this->author);

    app(InterestClusters::class)->compute($this->realm);

    $stored = InterestCluster::query()->where('realm_id', $this->realm->id)->orderBy('id')->get();
    expect($stored)->toHaveCount(2)
        ->and($stored[0]->members[0])->toBe(['id' => 'person-alex', 'name' => 'Alex'])
        ->and($stored[0]->interests)->toContain(['id' => 'work-juno-sessions', 'label' => 'Work', 'name' => 'Juno-60 Sessions'])
        ->and($stored[0]->basis_edge_ids)->toHaveCount(9)
        ->and($stored[1]->basis_edge_ids)->toHaveCount(8)
        ->and($stored[0]->computed_at)->not->toBeNull();
});

it('returns the same clusters in the same order on every run and replaces the stored ones', function () {
    writeClusterFixture($this->fixture, $this->realm, $this->author);

    $first = clusterIds(app(InterestClusters::class)->compute($this->realm));
    $second = clusterIds(app(InterestClusters::class)->compute($this->realm));

    expect($second)->toBe($first)
        ->and(InterestCluster::query()->where('realm_id', $this->realm->id)->count())->toBe(2);
});

it('leaves a person without a shared interest out of every cluster and forms no group of one', function () {
    writeClusterFixture($this->fixture, $this->realm, $this->author);
    writeClusterFact($this->fixture, $this->realm, $this->author, 'person-pat', 'DOES', 'activity-cooking');

    $clusters = app(InterestClusters::class)->compute($this->realm);

    expect(collect(clusterIds($clusters))->pluck('members')->flatten()->all())->not->toContain('person-pat')
        ->and($clusters)->toHaveCount(2);
});

it('builds no cluster from one person and their own interests', function () {
    writeClusterFact($this->fixture, $this->realm, $this->author, 'person-pat', 'DOES', 'activity-cooking');
    writeClusterFact($this->fixture, $this->realm, $this->author, 'person-pat', 'LIKES', 'work-dune');

    expect(app(InterestClusters::class)->compute($this->realm))->toBeEmpty();
});

it('lets an open interest edge pull a person into a cluster', function () {
    writeClusterFixture($this->fixture, $this->realm, $this->author);
    writeClusterFact($this->fixture, $this->realm, $this->author, 'person-pat', 'LIKES', 'work-arrival');
    writeClusterFact($this->fixture, $this->realm, $this->author, 'person-pat', 'WATCHED', 'work-severance');

    expect(clusterIds(app(InterestClusters::class)->compute($this->realm))[0]['members'])
        ->toBe(['person-kim', 'person-lou', 'person-noor', 'person-pat']);
});

it('does not use enrichment, closed or withdrawn edges', function () {
    writeClusterFixture($this->fixture, $this->realm, $this->author);
    $expected = clusterIds(app(InterestClusters::class)->compute($this->realm));
    writeClusterFact($this->fixture, $this->realm, $this->author, 'person-pat', 'LIKES', 'work-arrival', validFrom: CarbonImmutable::parse('2020-01-01'), validTo: CarbonImmutable::parse('2021-01-01'));
    writeClusterFact($this->fixture, $this->realm, $this->author, 'person-pat', 'LIKES', 'artist-villeneuve', validFrom: CarbonImmutable::now()->addYear());
    withdrawClusterNote(writeClusterFact($this->fixture, $this->realm, $this->author, 'person-pat', 'WATCHED', 'work-severance'));
    app(Neo4jConnection::class)->client()->run(
        "MATCH (p:Person {id: 'person-pat', realm_id: \$realm}), (g:Genre {id: 'genre-science-fiction', realm_id: \$realm})
        CREATE (p)-[:LIKES {id: 'enrichment-edge', realm_id: \$realm, origin: 'enrichment', enrichment_id: 1, enriched_node_id: 'genre-science-fiction', valid_from: datetime('2020-01-01T00:00:00Z')}]->(g)",
        ['realm' => $this->realm->id],
    );

    expect(clusterIds(app(InterestClusters::class)->compute($this->realm)))->toBe($expected);
});

it('uses only edges of its own realm and leaves the clusters of other realms alone', function () {
    $other = Realm::factory()->create();
    $otherFixture = prefixedClusterFixture($this->fixture, 'other-');
    writeClusterFixture($otherFixture, $other, $this->author);
    app(InterestClusters::class)->compute($other);
    writeClusterFact($this->fixture, $this->realm, $this->author, 'person-alex', 'LIKES', 'work-arrival');

    expect(app(InterestClusters::class)->compute($this->realm))->toBeEmpty()
        ->and(InterestCluster::query()->where('realm_id', $other->id)->count())->toBe(2);
});
