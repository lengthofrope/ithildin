<?php

use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('persists the active realm so it survives a fresh load of the user', function () {
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);

    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    expect(User::find($user->id)->active_realm_id)->toBe($realm->id);
});

it('refuses a non-admin switching to a realm without membership and keeps the active realm', function () {
    $user = User::factory()->create();
    $own = Realm::factory()->create();
    $foreign = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $own, RealmRole::Contributor);
    $switcher = app(ActiveRealmSwitcher::class);
    $switcher->switch($user, $own);

    expect(fn () => $switcher->switch($user, $foreign))->toThrow(AuthorizationException::class);

    expect(User::find($user->id)->active_realm_id)->toBe($own->id);
});

it('lets a global admin switch to a realm without membership', function () {
    $admin = User::factory()->globalAdmin()->create();
    $realm = Realm::factory()->create();

    app(ActiveRealmSwitcher::class)->switch($admin, $realm);

    expect(User::find($admin->id)->active_realm_id)->toBe($realm->id);
});
