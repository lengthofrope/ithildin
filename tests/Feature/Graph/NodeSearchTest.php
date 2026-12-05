<?php

use App\Graph\GraphSchema;
use App\Graph\ManualEntry;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(fn () => app(GraphSchema::class)->apply());

/**
 * A member with the role in the given realm (a fresh one by default), made active.
 */
function searchMember(RealmRole $role = RealmRole::Contributor, ?Realm $realm = null): User
{
    $user = User::factory()->create();
    $realm ??= Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    return $user->refresh();
}

/**
 * Add a work that is part of a collection of the name.
 */
function addToCollection(User $user, string $collection, NoteVisibility $visibility = NoteVisibility::Shared): void
{
    app(ManualEntry::class)->addFact($user, Realm::find($user->active_realm_id), ['label' => 'Work', 'name' => 'A record'], 'PART_OF', ['label' => 'Collection', 'name' => $collection], $visibility);
}

it('returns the visible nodes of the label that match the query', function () {
    $user = searchMember();
    addToCollection($user, 'Vinyl collection');

    $response = $this->actingAs($user)->getJson('/graph/nodes?label=Collection&q=vinyl')->assertOk();

    expect($response->json('nodes'))->toHaveCount(1)
        ->and($response->json('nodes.0'))->toMatchArray(['label' => 'Collection', 'name' => 'Vinyl collection'])
        ->and($response->json('nodes.0.id'))->toBeString();
});

it('leaves out nodes of other labels, private nodes of others and nodes of other realms', function () {
    $author = searchMember();
    $realm = Realm::find($author->active_realm_id);
    $peer = searchMember(RealmRole::Contributor, $realm);
    $outsider = searchMember();
    addToCollection($author, 'Vinyl shared');
    addToCollection($author, 'Vinyl secret', NoteVisibility::Private);
    addToCollection($outsider, 'Vinyl foreign');

    $names = fn (User $user, string $label) => collect($this->actingAs($user)->getJson("/graph/nodes?label={$label}&q=vinyl")->json('nodes'))->pluck('name')->all();

    expect($names($peer, 'Collection'))->toBe(['Vinyl shared'])
        ->and($names($author, 'Collection'))->toEqualCanonicalizing(['Vinyl shared', 'Vinyl secret'])
        ->and($names($author, 'Person'))->toBe([]);
});

it('refuses readers, unknown labels and an empty query', function () {
    $writer = searchMember();
    $peer = searchMember(RealmRole::ReaderAll, Realm::find($writer->active_realm_id));

    $this->actingAs($peer)->getJson('/graph/nodes?label=Collection&q=vinyl')->assertForbidden();
    $this->actingAs($writer)->getJson('/graph/nodes?label=Nonsense&q=vinyl')->assertUnprocessable();
    $this->actingAs($writer)->getJson('/graph/nodes?label=Collection&q=')->assertOk()->assertExactJson(['nodes' => []]);
});

it('limits the answer to twenty nodes', function () {
    $user = searchMember();

    foreach (range(1, 22) as $number) {
        addToCollection($user, "Vinyl {$number}");
    }

    $this->actingAs($user)->getJson('/graph/nodes?label=Collection&q=vinyl')->assertJsonCount(20, 'nodes');
});
