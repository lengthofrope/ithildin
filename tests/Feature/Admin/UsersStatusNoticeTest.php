<?php

use App\Models\Invitation;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function noticeAdmin(): array
{
    $realm = Realm::factory()->create();
    $admin = User::factory()->create();
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);

    return [$realm, $admin];
}

it('shows a Role changed notice after changing a role', function () {
    [$realm, $admin] = noticeAdmin();
    $sam = User::factory()->create();
    app(MembershipManager::class)->add($sam, $realm, RealmRole::ReaderAll);

    $this->actingAs($admin)->followingRedirects()
        ->patch("/admin/users/members/{$sam->id}", ['role' => 'contributor'])
        ->assertSee('<p class="account__notice" role="status">Role changed.</p>', false);
});

it('shows a Member removed notice after removing a member', function () {
    [$realm, $admin] = noticeAdmin();
    $sam = User::factory()->create();
    app(MembershipManager::class)->add($sam, $realm, RealmRole::Contributor);

    $this->actingAs($admin)->followingRedirects()
        ->delete("/admin/users/members/{$sam->id}")
        ->assertSee('<p class="account__notice" role="status">Member removed.</p>', false);
});

it('shows a Person added notice after adding a person', function () {
    [, $admin] = noticeAdmin();

    $this->actingAs($admin)->followingRedirects()
        ->post('/admin/users/members', ['name' => 'Grandma Rose'])
        ->assertSee('<p class="account__notice" role="status">Person added.</p>', false);
});

it('shows an Invitation revoked notice after revoking an invitation', function () {
    [, $admin] = noticeAdmin();
    $this->actingAs($admin)->post('/admin/users/invitations', ['name' => 'Sam', 'role' => 'contributor']);
    $invitation = Invitation::firstOrFail();

    $this->actingAs($admin)->followingRedirects()
        ->delete("/admin/users/invitations/{$invitation->id}")
        ->assertSee('<p class="account__notice" role="status">Invitation revoked.</p>', false);
});

it('shows no notice on a plain visit', function () {
    [, $admin] = noticeAdmin();

    $this->actingAs($admin)->get('/admin/users')->assertDontSee('role="status"', false);
});
