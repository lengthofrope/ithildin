<?php

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\RealmAccess;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('returns the role of the user in that realm, not in another realm', function () {
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    $other = Realm::factory()->create();
    RealmMembership::factory()->for($user)->for($other)->create(['role' => RealmRole::RealmAdmin]);
    RealmMembership::factory()->for($user)->for($realm)->create(['role' => RealmRole::Contributor]);
    RealmMembership::factory()->for(User::factory())->for($realm)->create(['role' => RealmRole::ReaderAll]);

    expect(app(RealmAccess::class)->role($user, $realm))->toBe(RealmRole::Contributor);
});

it('returns no role without a membership, also for a global admin', function () {
    $realm = Realm::factory()->create();
    RealmMembership::factory()->for(User::factory())->for($realm)->create(['role' => RealmRole::RealmAdmin]);

    expect(app(RealmAccess::class)->role(User::factory()->create(), $realm))->toBeNull()
        ->and(app(RealmAccess::class)->role(User::factory()->globalAdmin()->create(), $realm))->toBeNull();
});

it('lets only contributors and realm admins of that realm write', function (?RealmRole $role, bool $mayWrite) {
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    RealmMembership::factory()->for($user)->for(Realm::factory())->create(['role' => RealmRole::RealmAdmin]);
    if ($role !== null) {
        RealmMembership::factory()->for($user)->for($realm)->create(['role' => $role]);
    }

    expect(app(RealmAccess::class)->mayWrite($user, $realm))->toBe($mayWrite);
})->with([
    'reader_own' => [RealmRole::ReaderOwn, false],
    'reader_all' => [RealmRole::ReaderAll, false],
    'contributor' => [RealmRole::Contributor, true],
    'realm_admin' => [RealmRole::RealmAdmin, true],
    'non-member, realm admin elsewhere' => [null, false],
]);

it('lets a global admin write in a realm they are not a member of', function () {
    $realm = Realm::factory()->create();

    expect(app(RealmAccess::class)->mayWrite(User::factory()->globalAdmin()->create(), $realm))->toBeTrue();
});

it('lets only the realm admin of that realm manage its members', function (?RealmRole $role, bool $mayManage) {
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    RealmMembership::factory()->for($user)->for(Realm::factory())->create(['role' => RealmRole::RealmAdmin]);
    if ($role !== null) {
        RealmMembership::factory()->for($user)->for($realm)->create(['role' => $role]);
    }

    expect(app(RealmAccess::class)->mayManageMembers($user, $realm))->toBe($mayManage);
})->with([
    'reader_own' => [RealmRole::ReaderOwn, false],
    'reader_all' => [RealmRole::ReaderAll, false],
    'contributor' => [RealmRole::Contributor, false],
    'realm_admin' => [RealmRole::RealmAdmin, true],
    'non-member, realm admin elsewhere' => [null, false],
]);

it('lets a global admin manage members of a realm they are not a member of', function () {
    $realm = Realm::factory()->create();

    expect(app(RealmAccess::class)->mayManageMembers(User::factory()->globalAdmin()->create(), $realm))->toBeTrue();
});
