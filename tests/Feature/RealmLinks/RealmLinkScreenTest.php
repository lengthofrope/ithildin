<?php

use App\Graph\ManualEntry;
use App\Models\Realm;
use App\Models\RealmLink;
use App\Models\SameAsProposal;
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
});

it('refuses the screen and every action to anyone but a global admin', function () {
    $realmAdmin = User::factory()->create();
    app(MembershipManager::class)->add($realmAdmin, $this->a, RealmRole::RealmAdmin);
    app(MembershipManager::class)->add($realmAdmin, $this->b, RealmRole::RealmAdmin);
    $link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);
    $proposal = $link->proposals()->sole();

    $this->actingAs($realmAdmin)->get('/admin/realm-links')->assertForbidden();
    $this->actingAs($realmAdmin)->post('/admin/realm-links', ['realm_a' => $this->a->id, 'realm_b' => $this->b->id])->assertForbidden();
    $this->actingAs($realmAdmin)->post("/admin/realm-links/proposals/{$proposal->id}/approve")->assertForbidden();
    $this->actingAs($realmAdmin)->post("/admin/realm-links/proposals/{$proposal->id}/reject")->assertForbidden();
    $this->actingAs($realmAdmin)->delete("/admin/realm-links/{$link->id}")->assertForbidden();

    expect($proposal->refresh()->status)->toBe(SameAsProposal::OPEN)->and($link->refresh()->isActive())->toBeTrue();
});

it('links two realms from the form and lists the link with its proposals', function () {
    $this->actingAs($this->admin)->post('/admin/realm-links', ['realm_a' => $this->b->id, 'realm_b' => $this->a->id])
        ->assertRedirect('/admin/realm-links')
        ->assertSessionHas('status', 'realms-linked');

    $this->actingAs($this->admin)->get('/admin/realm-links')
        ->assertOk()
        ->assertSeeTextInOrder(['Family', 'Music'])
        ->assertSeeText('Bas')
        ->assertSeeText('Approve')
        ->assertSeeText('Unlink');
    expect(RealmLink::count())->toBe(1);
});

it('shows an error when the realms are already linked or the same', function () {
    app(RealmLinker::class)->link($this->admin, $this->a, $this->b);

    $this->actingAs($this->admin)->from('/admin/realm-links')->post('/admin/realm-links', ['realm_a' => $this->a->id, 'realm_b' => $this->b->id])
        ->assertRedirect('/admin/realm-links')
        ->assertSessionHasErrors('realm_b');
    $this->actingAs($this->admin)->from('/admin/realm-links')->post('/admin/realm-links', ['realm_a' => $this->a->id, 'realm_b' => $this->a->id])
        ->assertSessionHasErrors('realm_b');
    $this->actingAs($this->admin)->from('/admin/realm-links')->post('/admin/realm-links', ['realm_a' => $this->a->id, 'realm_b' => 999])
        ->assertSessionHasErrors('realm_b');

    expect(RealmLink::count())->toBe(1);
});

it('approves and rejects proposals and unlinks from the screen', function () {
    $link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);
    $proposal = $link->proposals()->sole();

    $this->actingAs($this->admin)->post("/admin/realm-links/proposals/{$proposal->id}/approve")
        ->assertRedirect('/admin/realm-links')
        ->assertSessionHas('status', 'same-as-approved');
    expect($proposal->refresh()->status)->toBe(SameAsProposal::APPROVED);

    $this->actingAs($this->admin)->from('/admin/realm-links')->post("/admin/realm-links/proposals/{$proposal->id}/reject")
        ->assertSessionHasErrors('proposal');

    $this->actingAs($this->admin)->delete("/admin/realm-links/{$link->id}")
        ->assertRedirect('/admin/realm-links')
        ->assertSessionHas('status', 'realms-unlinked');
    expect($link->refresh()->isActive())->toBeFalse();

    $this->actingAs($this->admin)->get('/admin/realm-links')->assertOk()->assertDontSeeText('Unlink');
});

it('names the proposal and the link inside each approve, reject and unlink button for screen readers', function () {
    app(RealmLinker::class)->link($this->admin, $this->a, $this->b);

    $this->actingAs($this->admin)->get('/admin/realm-links')
        ->assertOk()
        ->assertSee('Approve<span class="admin-users__sr"> Bas (Family) = Bas (Music)</span></button>', false)
        ->assertSee('Reject<span class="admin-users__sr"> Bas (Family) = Bas (Music)</span></button>', false)
        ->assertSee('Unlink<span class="admin-users__sr"> Family and Music</span></a>', false);
});

it('shows the link in the navigation of global admins only', function () {
    $member = User::factory()->create();
    app(MembershipManager::class)->add($member, $this->a, RealmRole::RealmAdmin);

    $this->actingAs($this->admin)->get('/admin/realms')->assertSee(route('admin.realm-links.index'));
    $this->actingAs($member)->get('/account/data')->assertDontSee(route('admin.realm-links.index'));
});
