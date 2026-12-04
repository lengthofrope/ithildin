<?php

use App\Models\Invitation;
use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipAction;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function invitingRealm(RealmRole $role): array
{
    $realm = Realm::factory()->create();
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    return [$realm, $user];
}

it('creates an invitation through Invitations and flashes the link once', function () {
    [$realm, $admin] = invitingRealm(RealmRole::RealmAdmin);

    $response = $this->actingAs($admin)
        ->post('/admin/users/invitations', ['name' => 'Sam', 'relation' => 'brother', 'role' => 'contributor', 'is_global_admin' => 1]);

    $response->assertRedirect('/admin/users');
    $invitation = Invitation::firstOrFail();
    expect($invitation->realm_id)->toBe($realm->id)
        ->and($invitation->role)->toBe(RealmRole::Contributor)
        ->and($invitation->name)->toBe('Sam');
    $link = session('invitationLink');
    expect($link)->toStartWith(url('/invitations/'))
        ->and(hash('sha256', basename($link)))->toBe($invitation->token_hash);
    expect(MembershipEvent::where('action', MembershipAction::Invited)->count())->toBe(1);
});

it('refuses creating an invitation below realm admin with 403 and stores nothing', function (RealmRole $role) {
    [, $user] = invitingRealm($role);

    $this->actingAs($user)->post('/admin/users/invitations', ['name' => 'Sam', 'role' => 'contributor'])->assertForbidden();

    expect(Invitation::count())->toBe(0)->and(MembershipEvent::count())->toBe(0);
})->with([RealmRole::ReaderOwn, RealmRole::ReaderAll, RealmRole::Contributor]);

it('validates the invitation form', function () {
    [, $admin] = invitingRealm(RealmRole::RealmAdmin);

    $this->actingAs($admin)->post('/admin/users/invitations', ['name' => '', 'role' => 'owner'])->assertSessionHasErrors(['name', 'role']);

    expect(Invitation::count())->toBe(0);
});

it('invites a subject-only member to sign in', function () {
    [$realm, $admin] = invitingRealm(RealmRole::RealmAdmin);
    $rose = User::create(['name' => 'Grandma Rose']);
    app(MembershipManager::class)->add($rose, $realm, RealmRole::ReaderOwn, 'grandmother');

    $this->actingAs($admin)
        ->post("/admin/users/members/{$rose->id}/invitation", ['role' => 'reader_all'])
        ->assertRedirect('/admin/users');

    $invitation = Invitation::firstOrFail();
    expect($invitation->subject_id)->toBe($rose->id)
        ->and($invitation->relation)->toBe('grandmother')
        ->and($invitation->role)->toBe(RealmRole::ReaderAll);
    expect(session('invitationLink'))->toStartWith(url('/invitations/'));
});

it('refuses inviting a member who already has a login to sign in with 403', function () {
    [$realm, $admin] = invitingRealm(RealmRole::RealmAdmin);
    $sam = User::factory()->create();
    app(MembershipManager::class)->add($sam, $realm, RealmRole::Contributor);

    $this->actingAs($admin)->post("/admin/users/members/{$sam->id}/invitation", ['role' => 'reader_all'])->assertForbidden();

    expect(Invitation::count())->toBe(0);
});

it('refuses a subject invitation by a contributor with 403', function () {
    [$realm, $contributor] = invitingRealm(RealmRole::Contributor);
    $rose = User::create(['name' => 'Rose']);
    app(MembershipManager::class)->add($rose, $realm, RealmRole::ReaderOwn);

    $this->actingAs($contributor)->post("/admin/users/members/{$rose->id}/invitation", ['role' => 'reader_all'])->assertForbidden();

    expect(Invitation::count())->toBe(0);
});

it('revokes a pending invitation through Invitations and logs it', function () {
    [$realm, $admin] = invitingRealm(RealmRole::RealmAdmin);
    $this->actingAs($admin)->post('/admin/users/invitations', ['name' => 'Sam', 'role' => 'contributor']);
    $invitation = Invitation::firstOrFail();

    $this->actingAs($admin)->delete("/admin/users/invitations/{$invitation->id}")->assertRedirect('/admin/users');

    expect($invitation->fresh()->revoked_at)->not->toBeNull();
    expect(MembershipEvent::where('action', MembershipAction::InvitationRevoked)->count())->toBe(1);
});

it('refuses revoking an invitation of a realm the user does not administer with 403', function () {
    [, $admin] = invitingRealm(RealmRole::RealmAdmin);
    [$otherRealm, $otherAdmin] = invitingRealm(RealmRole::RealmAdmin);
    $this->actingAs($otherAdmin)->post('/admin/users/invitations', ['name' => 'Sam', 'role' => 'contributor']);
    $invitation = Invitation::firstOrFail();

    $this->actingAs($admin)->delete("/admin/users/invitations/{$invitation->id}")->assertForbidden();

    expect($invitation->fresh()->revoked_at)->toBeNull();
    expect(MembershipEvent::where('action', MembershipAction::InvitationRevoked)->count())->toBe(0);
});
