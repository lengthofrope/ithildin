<?php

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\ActiveRealmResolver;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('returns the active realm while the user may still be in it', function () {
    $user = User::factory()->create();
    $default = Realm::factory()->create();
    $active = Realm::factory()->create();
    $members = app(MembershipManager::class);
    $members->add($user, $default, RealmRole::Contributor);
    $members->add($user, $active, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($user, $active);

    expect(app(ActiveRealmResolver::class)->resolve($user->fresh())?->id)->toBe($active->id);
});

it('falls back to the default realm when active_realm_id is null', function () {
    $user = User::factory()->create();
    $first = Realm::factory()->create();
    $second = Realm::factory()->create();
    $members = app(MembershipManager::class);
    $members->add($user, $first, RealmRole::Contributor);
    $members->add($user, $second, RealmRole::Contributor);
    $members->setDefault($user, $second);

    expect(app(ActiveRealmResolver::class)->resolve($user->fresh())?->id)->toBe($second->id);
});

it('falls back to the default realm when the membership of the active realm was removed', function () {
    $user = User::factory()->create();
    $default = Realm::factory()->create();
    $active = Realm::factory()->create();
    $members = app(MembershipManager::class);
    $members->add($user, $default, RealmRole::Contributor);
    $members->add($user, $active, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($user, $active);
    RealmMembership::where('user_id', $user->id)->where('realm_id', $active->id)->delete();

    expect(app(ActiveRealmResolver::class)->resolve($user->fresh())?->id)->toBe($default->id);
});

it('falls back to the default realm when the active realm was deleted', function () {
    $user = User::factory()->create();
    $default = Realm::factory()->create();
    $active = Realm::factory()->create();
    $members = app(MembershipManager::class);
    $members->add($user, $default, RealmRole::Contributor);
    $members->add($user, $active, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($user, $active);
    $active->delete();

    expect(app(ActiveRealmResolver::class)->resolve($user->fresh())?->id)->toBe($default->id);
});

it('keeps a global admin in the active realm without membership', function () {
    $admin = User::factory()->globalAdmin()->create();
    $realm = Realm::factory()->create();
    app(ActiveRealmSwitcher::class)->switch($admin, $realm);

    expect(app(ActiveRealmResolver::class)->resolve($admin->fresh())?->id)->toBe($realm->id);
});

it('returns null for a user without any membership', function () {
    $user = User::factory()->create();

    expect(app(ActiveRealmResolver::class)->resolve($user))->toBeNull();
});
