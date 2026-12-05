<?php

use App\Graph\ManualEntry;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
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
    app(ManualEntry::class)->addFact($this->user, $this->realm, ['label' => 'Person', 'name' => 'Bas'], 'PARENT_OF', ['label' => 'Person', 'name' => 'Lotte']);
    $this->bas = $this->graph()->run("MATCH (n {name: 'Bas'}) RETURN n.id AS id")->first()->get('id');
    $this->lotte = $this->graph()->run("MATCH (n {name: 'Lotte'}) RETURN n.id AS id")->first()->get('id');
    RealmMembership::where('user_id', $this->user->id)->where('realm_id', $this->realm->id)->update(['person_node_id' => $this->bas]);
    $this->edgeId = $this->graph()->run('MATCH ()-[r:PARENT_OF]->() RETURN r.id AS id')->first()->get('id');
});

it('builds People and facts on the page component with the add forms and the directory as grids', function () {
    $this->actingAs($this->user)->get('/graph/people')->assertOk()
        ->assertSee('class="page"', false)
        ->assertSee('graph__forms', false)
        ->assertSee('graph__people', false);
});

it('puts the person filters in one form grid and lists the facts as rows without bullets', function () {
    $this->actingAs($this->user)->get("/graph/people/{$this->bas}")->assertOk()
        ->assertSee('class="page"', false)
        ->assertSee('graph__filter form-grid', false)
        ->assertSee('graph__fact-actions', false)
        ->assertSee('graph__facts', false);
});

it('reads an incoming fact as other, relation, person and an outgoing fact as relation then other', function () {
    $this->actingAs($this->user)->get("/graph/people/{$this->lotte}")->assertOk()
        ->assertSeeText('Bas, parent of Lotte')
        ->assertDontSeeText('Bas ·')->assertDontSeeText('· Parent')->assertDontSeeText('· parent');
    $this->actingAs($this->user)->get("/graph/people/{$this->bas}")->assertOk()
        ->assertSeeText('Parent of Lotte');
});

it('builds the correction form on the narrow page with the choices as inline radio cards', function () {
    $this->actingAs($this->user)->get("/graph/facts/{$this->edgeId}/correct")->assertOk()
        ->assertSee('page page--narrow', false)
        ->assertSee('graph__choices', false)
        ->assertSee('graph__choice', false);
});
