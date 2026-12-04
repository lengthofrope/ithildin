<?php

use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('opens the users screen for the realm admin of the active realm', function () {
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, Realm::factory()->create(), RealmRole::RealmAdmin);

    $this->actingAs($user)->get('/admin/users')->assertOk();
});

it('opens the users screen for a global admin', function () {
    $admin = User::factory()->globalAdmin()->create();
    app(MembershipManager::class)->add($admin, Realm::factory()->create(), RealmRole::Contributor);

    $this->actingAs($admin)->get('/admin/users')->assertOk();
});

it('refuses the users screen to every other role', function (RealmRole $role) {
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, Realm::factory()->create(), $role);

    $this->actingAs($user)->get('/admin/users')->assertForbidden();
})->with([RealmRole::ReaderOwn, RealmRole::ReaderAll, RealmRole::Contributor]);

it('refuses a realm admin of another realm and a user without a realm', function () {
    $other = User::factory()->create();
    app(MembershipManager::class)->add($other, Realm::factory()->create(), RealmRole::RealmAdmin);
    $reader = User::factory()->create();
    app(MembershipManager::class)->add($reader, Realm::factory()->create(), RealmRole::ReaderAll);

    $this->actingAs($reader)->get('/admin/users')->assertForbidden();
    $this->actingAs(User::factory()->create())->get('/admin/users')->assertForbidden();
});

it('sends a guest to sign in', function () {
    $this->get('/admin/users')->assertRedirect('/login');
});
