<?php

use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->withoutVite());

it('shows Users and roles to the realm admin of the active realm', function () {
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, Realm::factory()->create(), RealmRole::RealmAdmin);

    $this->actingAs($user)->get('/account/data')->assertSee('href="'.route('admin.users.index').'"', false);
});

it('shows Users and roles to a global admin', function () {
    $admin = User::factory()->globalAdmin()->create();
    app(MembershipManager::class)->add($admin, Realm::factory()->create(), RealmRole::Contributor);

    $this->actingAs($admin)->get('/account/data')->assertSee('href="'.route('admin.users.index').'"', false);
});

it('hides Users and roles from every other role', function (RealmRole $role) {
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, Realm::factory()->create(), $role);

    $this->actingAs($user)->get('/account/data')->assertDontSee(route('admin.users.index'), false);
})->with([RealmRole::ReaderOwn, RealmRole::ReaderAll, RealmRole::Contributor]);

it('hides Users and roles when the active realm is one where the user is no realm admin', function () {
    $user = User::factory()->create();
    $managed = Realm::factory()->create();
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $managed, RealmRole::RealmAdmin);
    app(MembershipManager::class)->add($user, $other, RealmRole::ReaderAll);
    $user->forceFill(['active_realm_id' => $other->id])->save();

    $this->actingAs($user)->get('/account/data')->assertDontSee(route('admin.users.index'), false);
});

it('hides Users and roles from a global admin without an active realm, since the screen refuses them', function () {
    $admin = User::factory()->globalAdmin()->create();

    $this->actingAs($admin)->get('/account/data')->assertDontSee(route('admin.users.index'), false);
    $this->actingAs($admin)->get('/admin/users')->assertForbidden();
});
