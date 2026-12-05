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

    $this->actingAs($admin)->post('/admin/users/members', ['name' => ''])->assertSessionHasErrorsIn('addPerson', 'name');
});

it('shows a confirmation page for removing a member with their name, the notes remark, a DELETE form and a cancel link', function () {
    [$realm, $admin] = realmWith(RealmRole::RealmAdmin);
    $sam = User::factory()->create(['name' => 'Sam Example']);
    app(MembershipManager::class)->add($sam, $realm, RealmRole::ReaderAll);

    $this->actingAs($admin)
        ->get("/admin/users/members/{$sam->id}/remove")
        ->assertOk()
        ->assertSee('Sam Example')
        ->assertSee('notes stay')
        ->assertSee('name="_method" value="DELETE"', false)
        ->assertSee(route('admin.users.members.destroy', $sam->id), false)
        ->assertSee('Cancel')
        ->assertSee(route('admin.users.index'), false);

    expect(RealmMembership::where('user_id', $sam->id)->exists())->toBeTrue();
});

it('answers 404 on the removal confirmation for a user who is not a member of the active realm', function () {
    [$realm, $admin] = realmWith(RealmRole::RealmAdmin);
    $stranger = User::factory()->create();

    $this->actingAs($admin)->get("/admin/users/members/{$stranger->id}/remove")->assertNotFound();
});

it('answers 403 on the removal confirmation when the actor may not change the member', function () {
    [$realm, $admin] = realmWith(RealmRole::RealmAdmin);

    $this->actingAs($admin)->get("/admin/users/members/{$admin->id}/remove")->assertForbidden();
});

it('answers 403 on the removal confirmation for a role below realm admin', function () {
    [$realm, $actor] = realmWith(RealmRole::Contributor);
    $target = User::factory()->create();
    app(MembershipManager::class)->add($target, $realm, RealmRole::ReaderAll);

    $this->actingAs($actor)->get("/admin/users/members/{$target->id}/remove")->assertForbidden();
});

it('links Remove on the members table to the confirmation page instead of deleting directly', function () {
    [$realm, $admin] = realmWith(RealmRole::RealmAdmin);
    $sam = User::factory()->create();
    app(MembershipManager::class)->add($sam, $realm, RealmRole::ReaderAll);

    $this->actingAs($admin)
        ->get('/admin/users')
        ->assertSee(route('admin.users.members.confirm-removal', $sam->id), false);
});
