<?php

use App\Discovery\InterestClusters;
use App\Models\InterestCluster;
use App\Models\Realm;
use App\Models\User;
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
