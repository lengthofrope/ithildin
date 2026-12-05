<?php

use App\Graph\GraphAmendments;
use App\Graph\ManualEntry;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->withoutVite();
    $this->realm = Realm::factory()->create();
    $this->user = User::factory()->create();
    app(MembershipManager::class)->add($this->user, $this->realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($this->user, $this->realm);
    $this->user->refresh();
    app(ManualEntry::class)->addFact($this->user, $this->realm, ['label' => 'Person', 'name' => 'Bas'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    $this->bas = $this->graph()->run("MATCH (n {name: 'Bas'}) RETURN n.id AS id")->first()->get('id');
    $this->edgeId = $this->graph()->run('MATCH ()-[r:LIVES_IN]->() RETURN r.id AS id')->first()->get('id');
});

it('shows the facts of a person valid now', function () {
    $this->actingAs($this->user)->get("/graph/people/{$this->bas}")->assertOk()->assertSeeText('Bas')->assertSeeText('Utrecht');
});

it('links each person on People and facts to the page', function () {
    $this->actingAs($this->user)->get('/graph/people')->assertSee("/graph/people/{$this->bas}", false);
});

it('hides a closed fact by default and shows it, marked closed, on a date before it closed', function () {
    app(GraphAmendments::class)->close($this->user, $this->realm, $this->edgeId, CarbonImmutable::now()->addDays(10)->startOfDay());
    $this->travelTo(CarbonImmutable::now()->addDays(20));

    $this->actingAs($this->user)->get("/graph/people/{$this->bas}")->assertOk()->assertDontSeeText('Utrecht');
    $this->actingAs($this->user)->get("/graph/people/{$this->bas}?on=".CarbonImmutable::now()->subDays(15)->toDateString())
        ->assertSeeText('Utrecht')->assertSeeText('Closed');
});

it('filters on a period', function () {
    $this->actingAs($this->user)->get("/graph/people/{$this->bas}?from=2000-01-01&to=2000-12-31")->assertOk()->assertDontSeeText('Utrecht');
    $this->actingAs($this->user)->get("/graph/people/{$this->bas}?from=2000-01-01&to=2100-12-31")->assertSeeText('Utrecht');
});

it('rejects invalid dates', function () {
    $this->actingAs($this->user)->get("/graph/people/{$this->bas}?on=nonsense")->assertSessionHasErrors('on');
    $this->actingAs($this->user)->get("/graph/people/{$this->bas}?from=2020-02-01&to=2020-01-01")->assertSessionHasErrors('to');
});

it('answers 404 for an invisible person and for another realm', function () {
    $entry = app(ManualEntry::class);
    $author = User::factory()->create();
    app(MembershipManager::class)->add($author, $this->realm, RealmRole::Contributor);
    $entry->addPerson($author, $this->realm, 'Secret Sam', visibility: NoteVisibility::Private);
    $sam = $this->graph()->run("MATCH (n {name: 'Secret Sam'}) RETURN n.id AS id")->first()->get('id');
    $reader = User::factory()->create();
    app(MembershipManager::class)->add($reader, $this->realm, RealmRole::ReaderAll);
    app(ActiveRealmSwitcher::class)->switch($reader, $this->realm);

    $this->actingAs($reader->refresh())->get("/graph/people/{$sam}")->assertNotFound();
    $this->actingAs($reader)->get('/graph/people/unknown-id')->assertNotFound();
});

it('links only person ends and shows other ends as plain text with their label', function () {
    $placeId = $this->graph()->run("MATCH (n {name: 'Utrecht'}) RETURN n.id AS id")->first()->get('id');
    app(ManualEntry::class)->addFact($this->user, $this->realm, $this->bas, 'SIBLING_OF', ['label' => 'Person', 'name' => 'Lotte']);
    $lotte = $this->graph()->run("MATCH (n {name: 'Lotte'}) RETURN n.id AS id")->first()->get('id');

    $response = $this->actingAs($this->user)->get("/graph/people/{$this->bas}")->assertOk();
    $response->assertDontSee("/graph/people/{$placeId}", false)->assertSeeText('Utrecht')->assertSeeText('Place')->assertSee("/graph/people/{$lotte}", false);

    preg_match_all('#/graph/people/([\w-]+)#', $response->getContent(), $matches);
    foreach (array_unique($matches[1]) as $id) {
        $this->actingAs($this->user)->get("/graph/people/{$id}")->assertOk();
    }
});

it('reads an incoming fact from the other end to the person and an outgoing fact as relation then other end', function () {
    app(ManualEntry::class)->addFact($this->user, $this->realm, ['label' => 'Person', 'name' => 'Jan'], 'PARENT_OF', $this->bas);
    $jan = $this->graph()->run("MATCH (n {name: 'Jan'}) RETURN n.id AS id")->first()->get('id');

    $this->actingAs($this->user)->get("/graph/people/{$this->bas}")->assertOk()
        ->assertSeeText('Jan, parent of Bas')
        ->assertDontSeeText('Jan ·')->assertDontSeeText('· Parent')->assertDontSeeText('· parent')
        ->assertDontSeeText('incoming')
        ->assertDontSeeText('Parent of Jan');
    $this->actingAs($this->user)->get("/graph/people/{$jan}")->assertOk()
        ->assertSeeText('Parent of Bas')
        ->assertDontSeeText('incoming');
});

it('shows a fact written before edges had ids without correct or hide actions', function () {
    RealmMembership::where('user_id', $this->user->id)->where('realm_id', $this->realm->id)->update(['person_node_id' => $this->bas]);
    $this->graph()->run('MATCH ()-[r:LIVES_IN]->() REMOVE r.id');

    $this->actingAs($this->user)->get("/graph/people/{$this->bas}")->assertOk()
        ->assertSeeText('Utrecht')
        ->assertDontSee('/graph/facts/', false);
});
