<?php

use App\Discovery\CommonNeighbourSuggestions;
use App\Discovery\Discovery;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

require_once __DIR__.'/../../Fixtures/discovery/suggestions.php';

/**
 * A member of the realm with the given role, with the realm as their default.
 */
function screenMember(Realm $realm, RealmRole $role): User
{
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    return $user;
}

it('shows a visible suggestion on Home and on the Discovery page with people linked', function () {
    $scene = discoveryRealm();
    discoveryAlexAndSam($scene['note']);
    app(Discovery::class)->run($scene['realm']);
    $reader = screenMember($scene['realm'], RealmRole::ReaderAll);

    $this->actingAs($reader)->get(route('home'))
        ->assertOk()
        ->assertSee('Hidden connections')
        ->assertSee('Sam might like Series 4')
        ->assertSee('Alex')
        ->assertSee(route('discovery'), false);

    $this->actingAs($reader)->get(route('discovery'))
        ->assertOk()
        ->assertSee('Sam might like Series 4')
        ->assertSee(route('graph.people.show', 'alex'), false)
        ->assertSee(route('graph.people.show', 'sam'), false);
});

it('shows the highest-scoring suggestions on Home, not the first people alphabetically', function () {
    $scene = discoveryRealm();
    discoveryTaste($scene['note'], [
        ...discoveryLikes('abe', ['series-1', 'series-2', 'series-3']),
        ...discoveryLikes('bo', ['series-1', 'series-2', 'series-3', 'series-4', 'series-5', 'series-6']),
        ...discoveryLikes('zed', ['series-11', 'series-12', 'series-13', 'series-14']),
        ...discoveryLikes('yan', ['series-11', 'series-12', 'series-13', 'series-14', 'series-15']),
    ]);
    app(CommonNeighbourSuggestions::class)->compute($scene['realm']);
    $reader = screenMember($scene['realm'], RealmRole::ReaderAll);

    $this->actingAs($reader)->get(route('home'))->assertOk()->assertSee('Zed might like Series 15');
});

it('hides a suggestion from a reader who may not see one basis edge, on Home and the page', function () {
    $scene = discoveryRealm();
    discoveryTaste($scene['note'], [
        ...discoveryLikes('alex', ['series-1', 'series-2', 'series-3']),
        ...discoveryLikes('sam', ['series-1', 'series-2', 'series-3']),
    ]);
    $privateAuthor = screenMember($scene['realm'], RealmRole::Contributor);
    discoveryTaste(Note::factory()->private()->create(['realm_id' => $scene['realm']->id, 'author_id' => $privateAuthor->id]), [['LIKES', 'alex', 'series-4']]);
    app(CommonNeighbourSuggestions::class)->compute($scene['realm']);
    $reader = screenMember($scene['realm'], RealmRole::ReaderAll);

    $this->actingAs($reader)->get(route('home'))->assertOk()->assertDontSee('Sam might like')->assertDontSee('Hidden connections');
    $this->actingAs($reader)->get(route('discovery'))->assertOk()->assertDontSee('Sam might like');
    $this->actingAs($privateAuthor)->get(route('discovery'))->assertSee('Sam might like Series 4');
});

it('shows an empty state when the job has not run and nothing for a user without a realm', function () {
    $scene = discoveryRealm();
    $reader = screenMember($scene['realm'], RealmRole::ReaderAll);

    $this->actingAs($reader)->get(route('discovery'))->assertOk()->assertSee('Nothing found yet');
    $this->actingAs(User::factory()->create())->get(route('discovery'))->assertOk()->assertDontSee('Sam might like')->assertSee('Nothing found yet');
});

it('sends a guest to the login page', function () {
    $this->get(route('discovery'))->assertRedirect(route('login'));
});
