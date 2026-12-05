<?php

use App\Models\Invitation;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('names the person in every row control so repeated controls are distinguishable', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->create();
    $memberships = app(MembershipManager::class);
    $memberships->add($admin, $realm, RealmRole::RealmAdmin);
    $memberships->add(User::factory()->create(['name' => 'Sam Contributor']), $realm, RealmRole::Contributor);
    $memberships->add(User::create(['name' => 'Grandma Rose']), $realm, RealmRole::ReaderOwn);
    Invitation::create([
        'realm_id' => $realm->id, 'name' => 'Pending Pat', 'role' => RealmRole::Contributor, 'relation' => null,
        'inviter_id' => $admin->id, 'token_hash' => bin2hex(random_bytes(32)), 'expires_at' => now()->addDay(),
    ]);

    $html = $this->actingAs($admin)->get('/admin/users')->assertOk()->getContent();

    foreach (['Sam Contributor', 'Grandma Rose'] as $name) {
        expect($html)->toContain('>Role for '.$name.'</label>')
            ->and($html)->toContain('Change role<span class="admin-users__sr"> '.$name.'</span>')
            ->and($html)->toContain('Remove<span class="admin-users__sr"> '.$name.'</span>');
    }
    expect($html)->toContain('Invite to sign in<span class="admin-users__sr"> Grandma Rose</span>')
        ->and($html)->toContain('Revoke<span class="admin-users__sr"> Pending Pat</span>');
});
