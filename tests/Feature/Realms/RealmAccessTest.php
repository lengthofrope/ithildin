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
