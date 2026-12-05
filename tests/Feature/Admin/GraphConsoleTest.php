<?php

use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

it('shows the query form to a global admin', function () {
    $this->actingAs(User::factory()->globalAdmin()->create())
        ->get('/admin/graph')
        ->assertOk()
        ->assertSee('name="query"', false);
});

it('refuses every other role, realm admins included', function (RealmRole $role) {
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, Realm::factory()->create(), $role);

    $this->actingAs($user)->get('/admin/graph')->assertForbidden();
    $this->actingAs($user)->post('/admin/graph', ['query' => 'RETURN 1 AS x'])->assertForbidden();
})->with(RealmRole::cases());

it('redirects guests to sign in', function () {
    $this->get('/admin/graph')->assertRedirect();
});

it('shows the result table of a read query', function () {
    $this->graph()->run("CREATE (:Probe {name: 'Gandalf'})");

    $this->actingAs(User::factory()->globalAdmin()->create())
        ->post('/admin/graph', ['query' => 'MATCH (p:Probe) RETURN p.name AS who'])
        ->assertOk()
        ->assertSee('who')
        ->assertSee('Gandalf');
});

it('shows the error of a write query and changes nothing', function () {
    $this->actingAs(User::factory()->globalAdmin()->create())
        ->post('/admin/graph', ['query' => 'CREATE (:Evil) RETURN 1'])
        ->assertOk()
        ->assertSee('would change data');

    expect($this->graph()->run('MATCH (n) RETURN count(n) AS c')->first()->get('c'))->toBe(0);
});

it('shows the error of an invalid query', function () {
    $this->actingAs(User::factory()->globalAdmin()->create())
        ->post('/admin/graph', ['query' => 'MATCH (n RETURN n'])
        ->assertOk()
        ->assertSee('Invalid input');
});

it('requires a query', function () {
    $this->actingAs(User::factory()->globalAdmin()->create())
        ->post('/admin/graph', ['query' => ''])
        ->assertSessionHasErrors('query');
});

it('shows the Graph console navigation item to global admins only', function () {
    $admin = User::factory()->globalAdmin()->create();
    $this->actingAs($admin)->get('/')->assertSee('Graph console');

    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, Realm::factory()->create(), RealmRole::RealmAdmin);
    $this->actingAs($user)->get('/')->assertDontSee('Graph console');
});

it('prints booleans and null as readable words in the result table', function () {
    $this->actingAs(User::factory()->globalAdmin()->create())
        ->post('/admin/graph', ['query' => 'RETURN true AS a, false AS b, null AS c'])
        ->assertOk()
        ->assertSee('<td>true</td>', false)
        ->assertSee('<td>false</td>', false)
        ->assertSee('<td>null</td>', false);
});
