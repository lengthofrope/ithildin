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

it('changes the role of a membership and returns the previous role', function () {
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    $manager = app(MembershipManager::class);
    $manager->add($user, $realm, RealmRole::ReaderAll);

    $previous = $manager->changeRole($user, $realm, RealmRole::RealmAdmin);

    expect($previous)->toBe(RealmRole::ReaderAll);
    expect(RealmMembership::where('user_id', $user->id)->where('realm_id', $realm->id)->sole()->role)
        ->toBe(RealmRole::RealmAdmin);
});

it('leaves other memberships alone when changing a role', function () {
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    $manager = app(MembershipManager::class);
    $manager->add($user, $realm, RealmRole::ReaderAll);
    $elsewhere = $manager->add($user, Realm::factory()->create(), RealmRole::ReaderAll);
    $colleague = $manager->add(User::factory()->create(), $realm, RealmRole::ReaderAll);

    $manager->changeRole($user, $realm, RealmRole::Contributor);

    expect($elsewhere->fresh()->role)->toBe(RealmRole::ReaderAll);
    expect($colleague->fresh()->role)->toBe(RealmRole::ReaderAll);
});

it('refuses to change the role in a realm without membership', function () {
    expect(fn () => app(MembershipManager::class)->changeRole(User::factory()->create(), Realm::factory()->create(), RealmRole::Contributor))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
});

it('removes a membership that was not the default, keeps the default and returns the removed role', function () {
    $user = User::factory()->create();
    $manager = app(MembershipManager::class);
    $default = $manager->add($user, Realm::factory()->create(), RealmRole::ReaderOwn);
    $other = $manager->add($user, Realm::factory()->create(), RealmRole::Contributor);

    $previous = $manager->remove($user, $other->realm);

    expect($previous)->toBe(RealmRole::Contributor);
    expect(RealmMembership::find($other->id))->toBeNull();
    expect($default->fresh()->is_default)->toBeTrue();
});

it('makes the oldest remaining membership the default when the default is removed', function () {
    $user = User::factory()->create();
    $manager = app(MembershipManager::class);
    $default = $manager->add($user, Realm::factory()->create(), RealmRole::ReaderOwn);
    $oldest = $manager->add($user, Realm::factory()->create(), RealmRole::ReaderOwn);
    $newest = $manager->add($user, Realm::factory()->create(), RealmRole::ReaderOwn);
    $oldest->forceFill(['created_at' => now()->subDays(2)])->save();
    $newest->forceFill(['created_at' => now()->subDay()])->save();

    $manager->remove($user, $default->realm);

    expect($oldest->fresh()->is_default)->toBeTrue();
    expect($newest->fresh()->is_default)->toBeFalse();
});

it('leaves a user without memberships when their only one is removed', function () {
    $user = User::factory()->create();
    $manager = app(MembershipManager::class);
    $only = $manager->add($user, Realm::factory()->create(), RealmRole::ReaderOwn);

    $manager->remove($user, $only->realm);

    expect(RealmMembership::where('user_id', $user->id)->exists())->toBeFalse();
});

it('refuses to remove a membership that does not exist', function () {
    expect(fn () => app(MembershipManager::class)->remove(User::factory()->create(), Realm::factory()->create()))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
});
