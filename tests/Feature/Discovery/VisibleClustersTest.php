<?php

use App\Discovery\InterestClusters;
use App\Discovery\VisibleCluster;
use App\Discovery\VisibleClusters;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../Fixtures/discovery/clusters/scene.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->fixture = clusterFixture('two-groups');
});

/**
 * The member ids and interest ids of each visible cluster, in order.
 *
 * @param list<VisibleCluster> $clusters
 * @return list<array{members: list<string>, interests: list<string>}>
 */
function visibleClusterIds(array $clusters): array
{
    return array_map(fn (VisibleCluster $cluster) => [
        'members' => array_column($cluster->members, 'id'),
        'interests' => array_column($cluster->interests, 'id'),
    ], $clusters);
}

/**
 * The fixture written by a fellow member, with every fact from a shared note except the given ones, which come from that member's private notes.
 *
 * @param array{nodes: list<array<string, string>>, facts: list<array{0: string, 1: string, 2: string}>} $fixture
 * @param list<string> $private facts as "person TYPE item"
 * @return array<string, Note>
 */
function writeClustersWithPrivateFacts(array $fixture, Realm $realm, User $author, array $private): array
{
    $notes = [];

    foreach ($fixture['facts'] as [$person, $type, $item]) {
        $key = "{$person} {$type} {$item}";
        $visibility = in_array($key, $private, true) ? NoteVisibility::Private : NoteVisibility::Shared;
        $notes[$key] = writeClusterFact($fixture, $realm, $author, $person, $type, $item, $visibility);
    }

    return $notes;
}

$music = [
    'members' => ['person-alex', 'person-robin', 'person-sam'],
    'interests' => ['activity-making-music', 'artist-boards', 'genre-ambient', 'work-juno-sessions'],
];

it('shows only the members and interests whose basis edges the viewer may see', function (?RealmRole $role, bool $globalAdmin, array $kinds) use ($music) {
    $scene = roleMatrixScene($role, $globalAdmin);
    $fellow = User::factory()->create();
    app(MembershipManager::class)->add($fellow, $scene['realm'], RealmRole::Contributor);
    writeClustersWithPrivateFacts($this->fixture, $scene['realm'], $fellow, ['person-lou LIKES genre-science-fiction']);
    app(InterestClusters::class)->compute($scene['realm']);

    $visible = visibleClusterIds(app(VisibleClusters::class)->clusters($scene['user'], $scene['realm']));

    $expected = match (true) {
        in_array('others private', $kinds, true) => [$music, [
            'members' => ['person-kim', 'person-lou', 'person-noor'],
            'interests' => ['artist-villeneuve', 'genre-science-fiction', 'work-arrival', 'work-severance'],
        ]],
        in_array('others shared', $kinds, true) => [$music, [
            'members' => ['person-kim', 'person-lou', 'person-noor'],
            'interests' => ['artist-villeneuve', 'work-arrival', 'work-severance'],
        ]],
        default => [],
    };
    expect($visible)->toBe($expected);
})->with('role matrix');

it('drops a member whose only basis edges the viewer may not see', function () use ($music) {
    $realm = Realm::factory()->create();
    $reader = User::factory()->create();
    $fellow = User::factory()->create();
    app(MembershipManager::class)->add($reader, $realm, RealmRole::ReaderAll);
    writeClusterFixture($this->fixture, $realm, $fellow);
    writeClusterFact($this->fixture, $realm, $fellow, 'person-pat', 'LIKES', 'work-arrival', NoteVisibility::Private);
    writeClusterFact($this->fixture, $realm, $fellow, 'person-pat', 'WATCHED', 'work-severance', NoteVisibility::Private);
    app(InterestClusters::class)->compute($realm);

    expect(visibleClusterIds(app(VisibleClusters::class)->clusters($reader, $realm)))->toBe([
        [
            'members' => ['person-kim', 'person-lou', 'person-noor'],
            'interests' => ['artist-villeneuve', 'genre-science-fiction', 'work-arrival', 'work-severance'],
        ],
        $music,
    ]);
});

it('drops a cluster that falls below two members or loses every interest for the viewer', function () {
    $realm = Realm::factory()->create();
    $reader = User::factory()->create();
    $fellow = User::factory()->create();
    app(MembershipManager::class)->add($reader, $realm, RealmRole::ReaderAll);
    app(MembershipManager::class)->add($fellow, $realm, RealmRole::Contributor);
    writeClusterFact($this->fixture, $realm, $fellow, 'person-alex', 'LIKES', 'work-juno-sessions');
    writeClusterFact($this->fixture, $realm, $fellow, 'person-sam', 'OWNS', 'work-juno-sessions', NoteVisibility::Private);
    app(InterestClusters::class)->compute($realm);

    expect(app(VisibleClusters::class)->clusters($fellow, $realm))->toHaveCount(1)
        ->and(app(VisibleClusters::class)->clusters($reader, $realm))->toBe([]);
});

it('hides what a withdrawn note held without recomputing', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->create();
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);
    $notes = writeClusterFixture($this->fixture, $realm, $admin);
    app(InterestClusters::class)->compute($realm);

    withdrawClusterNote($notes['person-noor LIKES artist-villeneuve']);
    withdrawClusterNote($notes['person-noor WATCHED work-severance']);

    expect(visibleClusterIds(app(VisibleClusters::class)->clusters($admin, $realm))[1])->toBe([
        'members' => ['person-kim', 'person-lou'],
        'interests' => ['genre-science-fiction', 'work-arrival'],
    ]);
});

it('gives a user without access to the realm nothing and keeps clusters to their realm', function () {
    $realm = Realm::factory()->create();
    $otherRealm = Realm::factory()->create();
    $outsider = User::factory()->create();
    app(MembershipManager::class)->add($outsider, $otherRealm, RealmRole::RealmAdmin);
    writeClusterFixture($this->fixture, $realm, $outsider);
    app(InterestClusters::class)->compute($realm);

    expect(app(VisibleClusters::class)->clusters($outsider, $realm))->toBe([])
        ->and(app(VisibleClusters::class)->clusters($outsider, $otherRealm))->toBe([]);
});

it('carries the stored cluster id and computation time', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->create(['is_global_admin' => true]);
    writeClusterFixture($this->fixture, $realm, $admin);
    $stored = app(InterestClusters::class)->compute($realm);

    $visible = app(VisibleClusters::class)->clusters($admin, $realm);

    expect($visible[0]->id)->toBe($stored[0]->id)
        ->and($visible[0]->computedAt->equalTo($stored[0]->computed_at))->toBeTrue()
        ->and($visible[0]->members[0])->toBe(['id' => 'person-alex', 'name' => 'Alex']);
});
