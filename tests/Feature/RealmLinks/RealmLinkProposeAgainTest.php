<?php

use App\Graph\ManualEntry;
use App\Models\Realm;
use App\Models\SameAsProposal;
use App\Models\User;
use App\RealmLinks\RealmLinker;
use App\RealmLinks\RealmLinkRefused;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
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
    $this->realmAdmin = User::factory()->create();
    app(MembershipManager::class)->add($this->realmAdmin, $this->a, RealmRole::RealmAdmin);
    app(MembershipManager::class)->add($this->realmAdmin, $this->b, RealmRole::RealmAdmin);
});

/**
 * The names of the link's proposals as "nameA=nameB", sorted.
 *
 * @return list<string>
 */
function proposedNames(\App\Models\RealmLink $link): array
{
    return $link->proposals()->orderBy('name_a')->get()->map(fn (SameAsProposal $p) => "{$p->name_a}={$p->name_b}")->all();
}

it('proposes a node pair created after linking once the job runs again', function () {
    app(ManualEntry::class)->addFact($this->admin, $this->a, ['label' => 'Person', 'name' => 'Eva'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    app(ManualEntry::class)->addFact($this->admin, $this->b, ['label' => 'Person', 'name' => 'Eva'], 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop']);
    expect(proposedNames($this->link))->toBe(['Bas=Bas']);

    app(RealmLinker::class)->propose($this->admin, $this->link);

    expect(proposedNames($this->link))->toBe(['Bas=Bas', 'Eva=Eva']);
});

it('does not propose a decided pair again', function () {
    app(RealmLinker::class)->reject($this->admin, $this->link->proposals()->sole());

    app(RealmLinker::class)->propose($this->admin, $this->link);

    expect($this->link->proposals()->pluck('status')->all())->toBe([SameAsProposal::REJECTED]);
});

it('refuses anyone but a global admin, also a realm admin of both realms', function () {
    app(RealmLinker::class)->propose($this->realmAdmin->refresh(), $this->link);
})->throws(AuthorizationException::class);

it('refuses a link that is already unlinked', function () {
    app(RealmLinker::class)->unlink($this->admin, $this->link);

    app(RealmLinker::class)->propose($this->admin, $this->link);
})->throws(RealmLinkRefused::class);

it('proposes again from the screen and names both realms in the button', function () {
    app(ManualEntry::class)->addFact($this->admin, $this->a, ['label' => 'Person', 'name' => 'Eva'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    app(ManualEntry::class)->addFact($this->admin, $this->b, ['label' => 'Person', 'name' => 'Eva'], 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop']);

    $this->actingAs($this->admin)->get('/admin/realm-links')
        ->assertOk()
        ->assertSee('action="'.route('admin.realm-links.propose', $this->link).'"', false)
        ->assertSee('Propose again<span class="admin-users__sr"> Family and Music</span>', false);

    $this->actingAs($this->admin)->post("/admin/realm-links/{$this->link->id}/propose")
        ->assertRedirect('/admin/realm-links')
        ->assertSessionHas('status', 'same-as-proposing');

    expect(proposedNames($this->link))->toBe(['Bas=Bas', 'Eva=Eva']);
});

it('refuses proposing again from the screen to anyone but a global admin', function () {
    $this->actingAs($this->realmAdmin)->post("/admin/realm-links/{$this->link->id}/propose")->assertForbidden();
});

it('sends proposing again for an unlinked link back with a validation error', function () {
    app(RealmLinker::class)->unlink($this->admin, $this->link);

    $this->actingAs($this->admin)->from('/admin/realm-links')->post("/admin/realm-links/{$this->link->id}/propose")
        ->assertRedirect('/admin/realm-links')
        ->assertSessionHasErrors('link');
});
