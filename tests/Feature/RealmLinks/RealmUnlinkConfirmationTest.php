<?php

use App\Graph\ManualEntry;
use App\Models\Realm;
use App\Models\User;
use App\RealmLinks\RealmLinker;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->admin = User::factory()->globalAdmin()->create();
    $this->a = Realm::factory()->create(['name' => 'Family']);
    $this->b = Realm::factory()->create(['name' => 'Music']);
    app(ManualEntry::class)->addFact($this->admin, $this->a, ['label' => 'Person', 'name' => 'Bas'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    app(ManualEntry::class)->addFact($this->admin, $this->b, ['label' => 'Person', 'name' => 'Bas'], 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop']);
    $this->link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);
});

it('names both realms, counts the approved SAME_AS edges and warns about relinking', function () {
    app(RealmLinker::class)->approve($this->admin, $this->link->proposals()->sole());

    $this->actingAs($this->admin)->get(route('admin.realm-links.confirm-unlink', $this->link))
        ->assertOk()
        ->assertSeeTextInOrder(['Family', 'Music'])
        ->assertSeeText('1 approved SAME_AS link will be closed.')
        ->assertSeeText('Relinking does not propose pairs that were already approved or rejected again.')
        ->assertSee('action="'.route('admin.realm-links.destroy', $this->link).'"', false)
        ->assertSee('name="_method" value="DELETE"', false);
});

it('refuses the confirmation page to anyone but a global admin', function () {
    $realmAdmin = User::factory()->create();
    app(MembershipManager::class)->add($realmAdmin, $this->a, RealmRole::RealmAdmin);
    app(MembershipManager::class)->add($realmAdmin, $this->b, RealmRole::RealmAdmin);

    $this->actingAs($realmAdmin)->get("/admin/realm-links/{$this->link->id}/unlink")->assertForbidden();
});

it('sends a link that is already unlinked back with a validation error', function () {
    app(RealmLinker::class)->unlink($this->admin, $this->link);

    $this->actingAs($this->admin)->from('/admin/realm-links')->get("/admin/realm-links/{$this->link->id}/unlink")
        ->assertRedirect('/admin/realm-links')
        ->assertSessionHasErrors('link');
});

it('links to the confirmation page from the index instead of a DELETE form', function () {
    $this->actingAs($this->admin)->get('/admin/realm-links')
        ->assertOk()
        ->assertSee('href="'.route('admin.realm-links.confirm-unlink', $this->link).'"', false)
        ->assertDontSee('name="_method" value="DELETE"', false);
});
