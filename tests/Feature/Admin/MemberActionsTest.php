<?php

use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MembershipAction;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function realmWith(RealmRole $role, ?User $user = null): array
{
    $realm = Realm::factory()->create();
    $user ??= User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    return [$realm, $user];
}

it('lets a realm admin change a role through the member administration and logs it', function () {
    [$realm, $admin] = realmWith(RealmRole::RealmAdmin);
    $sam = User::factory()->create();
    app(MembershipManager::class)->add($sam, $realm, RealmRole::ReaderAll);

    $this->actingAs($admin)
        ->patch("/admin/users/members/{$sam->id}", ['role' => 'contributor'])
        ->assertRedirect('/admin/users');

    expect(RealmMembership::where('user_id', $sam->id)->value('role'))->toBe(RealmRole::Contributor);
    expect(MembershipEvent::where('action', MembershipAction::RoleChanged)->where('actor_id', $admin->id)->count())->toBe(1);
});

it('ignores a posted is_global_admin field when changing a role', function () {
    [$realm, $admin] = realmWith(RealmRole::RealmAdmin);
    $sam = User::factory()->create();
    app(MembershipManager::class)->add($sam, $realm, RealmRole::ReaderAll);

    $this->actingAs($admin)
        ->patch("/admin/users/members/{$sam->id}", ['role' => 'realm_admin', 'is_global_admin' => 1])
        ->assertRedirect('/admin/users');

    expect($sam->fresh()->is_global_admin)->toBeFalse();
});

it('refuses a role change by every role below realm admin with 403 and changes nothing', function (RealmRole $role) {
    [$realm, $actor] = realmWith($role);
    $target = User::factory()->create();
    app(MembershipManager::class)->add($target, $realm, RealmRole::ReaderAll);

    $this->actingAs($actor)
        ->patch("/admin/users/members/{$target->id}", ['role' => 'realm_admin'])
        ->assertForbidden();

    expect(RealmMembership::where('user_id', $target->id)->value('role'))->toBe(RealmRole::ReaderAll);
    expect(MembershipEvent::count())->toBe(0);
})->with([RealmRole::ReaderOwn, RealmRole::ReaderAll, RealmRole::Contributor]);

it('refuses a realm admin changing their own role or a global admin\'s', function () {
    [$realm, $admin] = realmWith(RealmRole::RealmAdmin);
    $global = User::factory()->globalAdmin()->create();
    app(MembershipManager::class)->add($global, $realm, RealmRole::Contributor);

    $this->actingAs($admin)->patch("/admin/users/members/{$admin->id}", ['role' => 'contributor'])->assertForbidden();
    $this->actingAs($admin)->patch("/admin/users/members/{$global->id}", ['role' => 'reader_all'])->assertForbidden();
    $this->actingAs($admin)->delete("/admin/users/members/{$global->id}")->assertForbidden();

    expect(RealmMembership::where('user_id', $admin->id)->value('role'))->toBe(RealmRole::RealmAdmin);
    expect(RealmMembership::where('user_id', $global->id)->value('role'))->toBe(RealmRole::Contributor);
});

it('rejects an unknown role', function () {
    [$realm, $admin] = realmWith(RealmRole::RealmAdmin);
    $sam = User::factory()->create();
    app(MembershipManager::class)->add($sam, $realm, RealmRole::ReaderAll);

    $this->actingAs($admin)->patch("/admin/users/members/{$sam->id}", ['role' => 'owner'])->assertSessionHasErrors('role');

    expect(RealmMembership::where('user_id', $sam->id)->value('role'))->toBe(RealmRole::ReaderAll);
});

it('removes a member through the member administration and logs it', function () {
    [$realm, $admin] = realmWith(RealmRole::RealmAdmin);
    $sam = User::factory()->create();
    app(MembershipManager::class)->add($sam, $realm, RealmRole::Contributor);

    $this->actingAs($admin)->delete("/admin/users/members/{$sam->id}")->assertRedirect('/admin/users');

    expect(RealmMembership::where('user_id', $sam->id)->count())->toBe(0);
    expect(MembershipEvent::where('action', MembershipAction::Removed)->count())->toBe(1);
});

it('refuses a removal by a contributor with 403', function () {
    [$realm, $contributor] = realmWith(RealmRole::Contributor);
    $sam = User::factory()->create();
    app(MembershipManager::class)->add($sam, $realm, RealmRole::Contributor);

    $this->actingAs($contributor)->delete("/admin/users/members/{$sam->id}")->assertForbidden();

    expect(RealmMembership::where('user_id', $sam->id)->count())->toBe(1);
});

it('adds a subject-only member and logs it', function () {
    [$realm, $admin] = realmWith(RealmRole::RealmAdmin);

    $this->actingAs($admin)
        ->post('/admin/users/members', ['name' => 'Grandma Rose', 'relation' => 'grandmother', 'is_global_admin' => 1])
        ->assertRedirect('/admin/users');

    $rose = User::where('name', 'Grandma Rose')->firstOrFail();
    expect($rose->username)->toBeNull()
        ->and($rose->is_global_admin)->toBeFalse();
    expect(RealmMembership::where('user_id', $rose->id)->where('realm_id', $realm->id)->first())
        ->role->toBe(RealmRole::ReaderOwn)
        ->relation->toBe('grandmother');
    expect(MembershipEvent::where('action', MembershipAction::SubjectAdded)->count())->toBe(1);
});

it('refuses adding a subject-only member to a realm the user does not administer', function () {
    [$realm, $contributor] = realmWith(RealmRole::Contributor);

    $this->actingAs($contributor)->post('/admin/users/members', ['name' => 'Rose'])->assertForbidden();
    $this->actingAs(User::factory()->create())->post('/admin/users/members', ['name' => 'Rose'])->assertForbidden();

    expect(User::where('name', 'Rose')->count())->toBe(0);
});

it('requires a name for a subject-only member', function () {
    [, $admin] = realmWith(RealmRole::RealmAdmin);

    $this->actingAs($admin)->post('/admin/users/members', ['name' => ''])->assertSessionHasErrors('name');
});
