<?php

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\RealmManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('lets a global admin create a realm and makes them its realm admin', function () {
    $admin = User::factory()->globalAdmin()->create();

    $realm = app(RealmManager::class)->create($admin, 'Music');

    expect($realm->name)->toBe('Music');
    $membership = RealmMembership::where('realm_id', $realm->id)->where('user_id', $admin->id)->sole();
    expect($membership->role)->toBe(RealmRole::RealmAdmin);
});

it('refuses realm creation for a non-admin and creates nothing', function () {
    $user = User::factory()->create();

    expect(fn () => app(RealmManager::class)->create($user, 'Music'))
        ->toThrow(AuthorizationException::class);
    expect(Realm::count())->toBe(0);
});

it('rejects a duplicate realm name without a second membership', function () {
    $admin = User::factory()->globalAdmin()->create();
    $manager = app(RealmManager::class);
    $manager->create($admin, 'Music');

    expect(fn () => $manager->create($admin, 'Music'))->toThrow(ValidationException::class);
    expect(Realm::count())->toBe(1);
    expect(RealmMembership::count())->toBe(1);
});

it('lets a global admin rename a realm', function () {
    $admin = User::factory()->globalAdmin()->create();
    $realm = Realm::factory()->create(['name' => 'Music']);

    $renamed = app(RealmManager::class)->rename($admin, $realm, 'Records');

    expect($renamed->name)->toBe('Records');
    expect($realm->fresh()->name)->toBe('Records');
});

it('refuses a rename by a non-admin, even a realm admin of that realm', function () {
    $realmAdmin = User::factory()->create();
    $realm = Realm::factory()->create(['name' => 'Music']);
    RealmMembership::factory()->create([
        'user_id' => $realmAdmin->id,
        'realm_id' => $realm->id,
        'role' => RealmRole::RealmAdmin,
    ]);

    expect(fn () => app(RealmManager::class)->rename($realmAdmin, $realm, 'Records'))
        ->toThrow(AuthorizationException::class);
    expect($realm->fresh()->name)->toBe('Music');
});

it('rejects renaming to the name of another realm but allows keeping the own name', function () {
    $admin = User::factory()->globalAdmin()->create();
    Realm::factory()->create(['name' => 'Music']);
    $realm = Realm::factory()->create(['name' => 'Films']);
    $manager = app(RealmManager::class);

    expect(fn () => $manager->rename($admin, $realm, 'Music'))->toThrow(ValidationException::class);
    expect($manager->rename($admin, $realm, 'Films')->name)->toBe('Films');
});

it('rejects a blank realm name', function () {
    $admin = User::factory()->globalAdmin()->create();

    expect(fn () => app(RealmManager::class)->create($admin, '   '))->toThrow(ValidationException::class);
});
