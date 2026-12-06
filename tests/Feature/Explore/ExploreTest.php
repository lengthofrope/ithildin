<?php

use App\Graph\GraphSchema;
use App\Graph\ManualEntry;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->withoutVite();
    app(GraphSchema::class)->apply();
});

/**
 * A member with the role in the given realm (a fresh one by default), made active.
 */
function exploreMember(RealmRole $role = RealmRole::Contributor, ?Realm $realm = null): User
{
    $user = User::factory()->create();
    $realm ??= Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    return $user->refresh();
}

/**
 * Write "Bas LIKES Vinyl" as the user and return the two node ids.
 *
 * @return array{person: string, work: string}
 */
function exploreFact(User $user, string $person = 'Bas', string $work = 'Abbey Road', NoteVisibility $visibility = NoteVisibility::Shared): array
{
    $result = app(ManualEntry::class)->addFact($user, Realm::find($user->active_realm_id), ['label' => 'Person', 'name' => $person], 'LIKES', ['label' => 'Work', 'name' => $work], $visibility);

    $edge = $result->payload['edges'][0];

    return ['person' => $edge['from'], 'work' => $edge['to']];
}

it('redirects a guest to the login page on every explore route', function (string $uri) {
    $this->get($uri)->assertRedirect();
})->with(['/explore', '/explore/overview', '/explore/search?q=a', '/explore/neighbourhood/x']);

it('answers 404 on every explore route for a user without an active realm', function (string $uri) {
    $user = User::factory()->create();

    $this->actingAs($user)->getJson($uri)->assertNotFound();
})->with(['/explore', '/explore/overview', '/explore/search?q=a', '/explore/neighbourhood/x']);

it('renders the page contract with the start neighbourhood in the list view', function () {
    $user = exploreMember();
    $ids = exploreFact($user);

    $html = $this->actingAs($user)->get('/explore?node='.$ids['person'])->assertOk()->getContent();

    expect($html)->toContain('data-graph-explorer')
        ->toContain('data-start-node="'.$ids['person'].'"')
        ->toContain('data-neighbourhood-url=')
        ->toContain('data-explore-canvas')
        ->toContain('data-node-id="'.$ids['work'].'"')
        ->toContain('Abbey Road')
        ->not->toContain('<script')
        ->not->toContain('style="');
});

it('answers 404 on the page for an unknown, invisible or other-realm node', function () {
    $author = exploreMember();
    $private = exploreFact($author, 'Secret', 'Hidden', NoteVisibility::Private);
    $foreign = exploreFact(exploreMember(), 'Foreign', 'Elsewhere');
    $peer = exploreMember(RealmRole::Contributor, Realm::find($author->active_realm_id));

    $this->actingAs($peer)->get('/explore?node=nope')->assertNotFound();
    $this->actingAs($peer)->get('/explore?node='.$private['person'])->assertNotFound();
    $this->actingAs($peer)->get('/explore?node='.$foreign['person'])->assertNotFound();
});

it('starts at the linked person when it is visible and shows a hint otherwise', function () {
    $user = exploreMember();
    $ids = exploreFact($user);

    $hint = $this->actingAs($user)->get('/explore')->assertOk()->getContent();
    expect($hint)->toContain('data-start-node=""')->toContain('Search for a node to start');

    RealmMembership::where('user_id', $user->id)->update(['person_node_id' => $ids['person']]);
    $linked = $this->actingAs($user)->get('/explore')->assertOk()->getContent();

    expect($linked)->toContain('data-start-node="'.$ids['person'].'"')->toContain('Abbey Road');
});

it('starts empty when the linked person is not visible', function () {
    $author = exploreMember();
    $realm = Realm::find($author->active_realm_id);
    $private = exploreFact($author, 'Secret', 'Hidden', NoteVisibility::Private);
    $peer = exploreMember(RealmRole::Contributor, $realm);
    RealmMembership::where('user_id', $peer->id)->update(['person_node_id' => $private['person']]);

    $this->actingAs($peer)->get('/explore')->assertOk()->assertSee('data-start-node=""', false);
});

it('returns the neighbourhood JSON for a visible node, readers included', function () {
    $author = exploreMember();
    $ids = exploreFact($author);
    $reader = exploreMember(RealmRole::ReaderAll, Realm::find($author->active_realm_id));

    $json = $this->actingAs($reader)->getJson('/explore/neighbourhood/'.$ids['person'])->assertOk()->json();

    expect($json['node']['id'])->toBe($ids['person'])
        ->and(array_column($json['nodes'], 'name'))->toContain('Abbey Road')
        ->and($json['edges'][0]['type'])->toBe('LIKES')
        ->and($json['cut'])->toBeFalse();
});

it('answers 404 on the neighbourhood for an unknown, invisible or other-realm node', function () {
    $author = exploreMember();
    $private = exploreFact($author, 'Secret', 'Hidden', NoteVisibility::Private);
    $foreign = exploreFact(exploreMember(), 'Foreign', 'Elsewhere');
    $peer = exploreMember(RealmRole::Contributor, Realm::find($author->active_realm_id));

    foreach (['nope', $private['person'], $foreign['person']] as $id) {
        $this->actingAs($peer)->getJson('/explore/neighbourhood/'.$id)->assertNotFound();
    }
});

it('returns the overview JSON of the active realm without private edges of others', function () {
    $author = exploreMember();
    exploreFact($author);
    exploreFact($author, 'Secret', 'Hidden', NoteVisibility::Private);
    exploreFact(exploreMember(), 'Foreign', 'Elsewhere');
    $peer = exploreMember(RealmRole::ReaderAll, Realm::find($author->active_realm_id));

    $json = $this->actingAs($peer)->getJson('/explore/overview')->assertOk()->json();

    expect($json['node'])->toBeNull()
        ->and(array_column($json['nodes'], 'name'))->toEqualCanonicalizing(['Bas', 'Abbey Road']);
});

it('searches visible nodes of any label for readers too', function () {
    $author = exploreMember();
    exploreFact($author, 'Bas', 'Abbey Road');
    exploreFact($author, 'Secret', 'Abbey Hidden', NoteVisibility::Private);
    $reader = exploreMember(RealmRole::ReaderAll, Realm::find($author->active_realm_id));

    $nodes = $this->actingAs($reader)->getJson('/explore/search?q=abbey')->assertOk()->json('nodes');

    expect(array_column($nodes, 'name'))->toBe(['Abbey Road'])
        ->and($nodes[0])->toHaveKeys(['id', 'label', 'name'])
        ->and($nodes[0]['label'])->toBe('Work');
});

it('returns an empty list for an empty query and rejects one over 200 characters', function () {
    $user = exploreMember();

    $this->actingAs($user)->getJson('/explore/search?q=')->assertOk()->assertExactJson(['nodes' => []]);
    $this->actingAs($user)->getJson('/explore/search?q='.str_repeat('a', 201))->assertUnprocessable();
});

it('links a person in the list view to its page and any other node back to the graph', function () {
    $user = exploreMember();
    $ids = exploreFact($user);

    $html = $this->actingAs($user)->get('/explore?node='.$ids['person'])->assertOk()->getContent();

    expect($html)->toContain('href="'.route('graph.people.show', $ids['person']).'"')
        ->toContain('href="'.e(route('explore.show', ['node' => $ids['work']])).'"')
        ->not->toContain('href="'.route('graph.people.show', $ids['work']).'"');
});

it('gives the explorer root a template for graph page links', function () {
    $user = exploreMember();

    $html = $this->actingAs($user)->get('/explore')->getContent();

    expect($html)->toContain('data-explore-url="'.e(route('explore.show', ['node' => '__ID__'])).'"');
});

it('announces notices as a status and labels the search input', function () {
    $user = exploreMember();

    $html = $this->actingAs($user)->get('/explore')->getContent();

    expect($html)
        ->toMatch('/<p[^>]*role="status"[^>]*data-explore-notice|<p[^>]*data-explore-notice[^>]*role="status"/')
        ->toMatch('/<label[^>]*for="explore-search"[^>]*>\s*Search the graph\s*<\/label>/')
        ->toMatch('/<input[^>]*id="explore-search"/');
});
