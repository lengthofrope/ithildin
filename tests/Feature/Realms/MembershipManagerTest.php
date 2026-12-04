<?php

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmManager;
use App\Realms\RealmRole;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('makes the first membership of a user the default', function () {
    $user = User::factory()->create();
    $realm = Realm::factory()->create();

    $membership = app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);

    expect($membership->is_default)->toBeTrue();
    expect($membership->role)->toBe(RealmRole::Contributor);
});

it('keeps the default on the first membership when a second is added', function () {
    $user = User::factory()->create();
    $manager = app(MembershipManager::class);
    $first = $manager->add($user, Realm::factory()->create(), RealmRole::ReaderOwn);

    $second = $manager->add($user, Realm::factory()->create(), RealmRole::ReaderOwn);

    expect($second->is_default)->toBeFalse();
    expect($first->fresh()->is_default)->toBeTrue();
});

it('moves the default to another realm and unsets the previous one', function () {
    $user = User::factory()->create();
    $manager = app(MembershipManager::class);
    $first = $manager->add($user, Realm::factory()->create(), RealmRole::ReaderOwn);
    $second = $manager->add($user, Realm::factory()->create(), RealmRole::ReaderOwn);

    $manager->setDefault($user, $second->realm);

    expect($first->fresh()->is_default)->toBeFalse();
    expect($second->fresh()->is_default)->toBeTrue();
    expect(RealmMembership::where('user_id', $user->id)->where('is_default', true)->count())->toBe(1);
});

it('leaves the default unchanged when the target realm has no membership', function () {
    $user = User::factory()->create();
    $manager = app(MembershipManager::class);
    $first = $manager->add($user, Realm::factory()->create(), RealmRole::ReaderOwn);

    expect(fn () => $manager->setDefault($user, Realm::factory()->create()))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect($first->fresh()->is_default)->toBeTrue();
});

it('does not touch the default of another user', function () {
    $manager = app(MembershipManager::class);
    $realm = Realm::factory()->create();
    $other = $manager->add(User::factory()->create(), $realm, RealmRole::ReaderOwn);
    $user = User::factory()->create();
    $manager->add($user, Realm::factory()->create(), RealmRole::ReaderOwn);
    $mine = $manager->add($user, $realm, RealmRole::ReaderOwn);

    $manager->setDefault($user, $realm);

    expect($other->fresh()->is_default)->toBeTrue();
    expect($mine->fresh()->is_default)->toBeTrue();
});

it('rejects a duplicate membership for the same realm', function () {
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    $manager = app(MembershipManager::class);
    $manager->add($user, $realm, RealmRole::ReaderOwn);

    expect(fn () => $manager->add($user, $realm, RealmRole::Contributor))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('makes the realm created by a global admin their default when it is their first membership', function () {
    $admin = User::factory()->globalAdmin()->create();
    $manager = app(RealmManager::class);

    $first = $manager->create($admin, 'Music');
    $second = $manager->create($admin, 'Films');

    expect(RealmMembership::where('realm_id', $first->id)->sole()->is_default)->toBeTrue();
    expect(RealmMembership::where('realm_id', $second->id)->sole()->is_default)->toBeFalse();
});
