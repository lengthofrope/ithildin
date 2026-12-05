<?php

use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A user holding the role in an active realm.
 */
function userWithRole(RealmRole $role): User
{
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    return $user->refresh();
}

it('hides the capture form from readers and says their role is read-only', function (RealmRole $role) {
    $this->actingAs(userWithRole($role))->get('/')
        ->assertOk()
        ->assertDontSee('data-capture-form', false)
        ->assertSee('Your role in this realm is read-only.');
})->with([RealmRole::ReaderOwn, RealmRole::ReaderAll]);

it('still shows the capture form to contributors and realm admins', function (RealmRole $role) {
    $this->actingAs(userWithRole($role))->get('/')
        ->assertOk()
        ->assertSee('data-capture-form', false)
        ->assertDontSee('read-only');
})->with([RealmRole::Contributor, RealmRole::RealmAdmin]);

it('shows the capture form to a global admin without a membership', function () {
    $admin = User::factory()->create(['is_global_admin' => true]);
    $realm = Realm::factory()->create();
    app(ActiveRealmSwitcher::class)->switch($admin, $realm);

    $this->actingAs($admin->refresh())->get('/')->assertOk()->assertSee('data-capture-form', false);
});
