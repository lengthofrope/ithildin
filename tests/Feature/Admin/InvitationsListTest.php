<?php

use App\Models\Invitation;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function adminOfRealm(): array
{
    $realm = Realm::factory()->create();
    $admin = User::factory()->create();
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);

    return [$realm, $admin];
}

it('shows the invitation link once after creating an invitation', function () {
    [, $admin] = adminOfRealm();

    $this->actingAs($admin)->post('/admin/users/invitations', ['name' => 'Sam', 'relation' => 'brother', 'role' => 'contributor']);
    $link = session('invitationLink');

    $this->actingAs($admin)->get('/admin/users')->assertOk()->assertSee($link);
    $this->actingAs($admin)->get('/admin/users')->assertOk()->assertDontSee($link);
});

it('lists pending invitations with role, expiry and a revoke action', function () {
    [$realm, $admin] = adminOfRealm();
    $this->actingAs($admin)->post('/admin/users/invitations', ['name' => 'Sam Invitee', 'role' => 'contributor']);
    $invitation = Invitation::firstOrFail();

    $page = $this->actingAs($admin)->get('/admin/users');

    $page->assertSeeInOrder(['Pending invitations', 'Sam Invitee', 'Contributor', $invitation->expires_at->toDateString(), 'Revoke'])
        ->assertSee(route('admin.users.invitations.destroy', $invitation->id), false);
});

it('leaves accepted, revoked, expired and other realm invitations out of the pending list', function () {
    [$realm, $admin] = adminOfRealm();
    $other = Realm::factory()->create();
    $make = fn (array $attributes) => Invitation::create($attributes + [
        'realm_id' => $realm->id, 'role' => RealmRole::Contributor, 'relation' => null,
        'inviter_id' => $admin->id, 'token_hash' => bin2hex(random_bytes(32)), 'expires_at' => now()->addDay(),
    ]);
    $make(['name' => 'Accepted Ann', 'accepted_at' => now()]);
    $make(['name' => 'Revoked Rob', 'revoked_at' => now()]);
    $make(['name' => 'Expired Eve', 'expires_at' => now()->subMinute()]);
    $make(['name' => 'Elsewhere Ed', 'realm_id' => $other->id]);

    $this->actingAs($admin)->get('/admin/users')->assertOk()
        ->assertDontSee('Accepted Ann')->assertDontSee('Revoked Rob')
        ->assertDontSee('Expired Eve')->assertDontSee('Elsewhere Ed');
});

it('renders the invite form with name, relation and role', function () {
    [, $admin] = adminOfRealm();

    $this->actingAs($admin)->get('/admin/users')
        ->assertSee(route('admin.users.invitations.store'), false)
        ->assertSee('name="relation"', false);
});
