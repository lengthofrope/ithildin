<?php

use App\Discovery\CommonNeighbourSuggestions;
use App\Discovery\VisibleDiscovery;
use App\Models\DiscoverySuggestion;
use App\Models\Note;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

require_once __DIR__.'/../../Fixtures/discovery/suggestions.php';

/**
 * A member of the realm with the given role.
 */
function discoveryMember(\App\Models\Realm $realm, RealmRole $role): User
{
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    return $user;
}

/**
 * The items suggested to the user in the realm, as "for person: item".
 *
 * @return list<string>
 */
function visibleSuggestions(User $user, \App\Models\Realm $realm): array
{
    return app(VisibleDiscovery::class)->suggestions($user, $realm)
        ->map(fn (DiscoverySuggestion $suggestion) => "{$suggestion->for_person_id}: {$suggestion->item_node_id}")
        ->all();
}

it('shows the suggestion to a member who sees all seven basis edges', function (RealmRole $role) {
    $scene = discoveryRealm();
    discoveryAlexAndSam($scene['note']);
    app(CommonNeighbourSuggestions::class)->compute($scene['realm']);

    expect(visibleSuggestions(discoveryMember($scene['realm'], $role), $scene['realm']))->toBe(['sam: series-4']);
})->with([RealmRole::ReaderAll, RealmRole::Contributor, RealmRole::RealmAdmin]);

it('hides the suggestion from a reader when one basis edge comes from another member\'s private note', function () {
    $scene = discoveryRealm();
    discoveryTaste($scene['note'], [
        ...discoveryLikes('alex', ['series-1', 'series-2', 'series-3']),
        ...discoveryLikes('sam', ['series-1', 'series-2', 'series-3']),
    ]);
    $privateAuthor = discoveryMember($scene['realm'], RealmRole::Contributor);
    discoveryTaste(Note::factory()->private()->create(['realm_id' => $scene['realm']->id, 'author_id' => $privateAuthor->id]), [['LIKES', 'alex', 'series-4']]);
    app(CommonNeighbourSuggestions::class)->compute($scene['realm']);

    expect(visibleSuggestions(discoveryMember($scene['realm'], RealmRole::ReaderAll), $scene['realm']))->toBe([])
        ->and(visibleSuggestions($scene['author'], $scene['realm']))->toBe([])
        ->and(visibleSuggestions($privateAuthor, $scene['realm']))->toBe(['sam: series-4'])
        ->and(visibleSuggestions(discoveryMember($scene['realm'], RealmRole::RealmAdmin), $scene['realm']))->toBe(['sam: series-4']);
});

it('hides the suggestion from a reader when one basis edge is hidden for someone else', function () {
    $scene = discoveryRealm();
    discoveryAlexAndSam($scene['note']);
    app(CommonNeighbourSuggestions::class)->compute($scene['realm']);
    $hiddenFor = discoveryMember($scene['realm'], RealmRole::ReaderAll);
    discoveryCypher("MATCH ({id: 'sam'})-[r]->({id: 'series-2'}) SET r.hidden_for = \$user", ['user' => $hiddenFor->id]);

    expect(visibleSuggestions(discoveryMember($scene['realm'], RealmRole::ReaderAll), $scene['realm']))->toBe([])
        ->and(visibleSuggestions($hiddenFor, $scene['realm']))->toBe(['sam: series-4']);
});

it('hides the suggestion from everyone once a basis note is withdrawn, without recomputing', function () {
    $scene = discoveryRealm();
    discoveryAlexAndSam($scene['note']);
    app(CommonNeighbourSuggestions::class)->compute($scene['realm']);
    $admin = discoveryMember($scene['realm'], RealmRole::RealmAdmin);
    $globalAdmin = User::factory()->create(['is_global_admin' => true]);
    expect(visibleSuggestions($admin, $scene['realm']))->toBe(['sam: series-4']);

    discoveryCypher('MATCH ()-[r {source_note_id: $id}]-() SET r.withdrawn_at = $at', ['id' => $scene['note']->id, 'at' => now()->toIso8601String()]);

    expect(visibleSuggestions($admin, $scene['realm']))->toBe([])
        ->and(visibleSuggestions($globalAdmin, $scene['realm']))->toBe([])
        ->and(visibleSuggestions($scene['author'], $scene['realm']))->toBe([]);
});

it('gives nothing to a user without access to the realm, also a member of another realm', function () {
    $scene = discoveryRealm();
    discoveryAlexAndSam($scene['note']);
    app(CommonNeighbourSuggestions::class)->compute($scene['realm']);
    $otherRealmAdmin = discoveryMember(discoveryRealm()['realm'], RealmRole::RealmAdmin);

    expect(visibleSuggestions(User::factory()->create(), $scene['realm']))->toBe([])
        ->and(visibleSuggestions($otherRealmAdmin, $scene['realm']))->toBe([]);
});

it('shows only the asked realm\'s suggestions', function () {
    $first = discoveryRealm();
    $second = discoveryRealm();
    discoveryAlexAndSam($first['note']);
    discoveryAlexAndSam($second['note'], 'b-');
    app(CommonNeighbourSuggestions::class)->compute($first['realm']);
    app(CommonNeighbourSuggestions::class)->compute($second['realm']);
    $globalAdmin = User::factory()->create(['is_global_admin' => true]);

    expect(visibleSuggestions($globalAdmin, $first['realm']))->toBe(['sam: series-4'])
        ->and(visibleSuggestions($globalAdmin, $second['realm']))->toBe(['b-sam: series-b-4']);
});
