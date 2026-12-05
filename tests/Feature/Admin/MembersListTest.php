<?php

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the members list with a no login row and an invite action for subject-only members', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->create();
    $memberships = app(MembershipManager::class);
    $memberships->add($admin, $realm, RealmRole::RealmAdmin);
    $sam = User::factory()->create(['name' => 'Sam Contributor']);
    $memberships->add($sam, $realm, RealmRole::Contributor, 'brother');
    $grandma = User::create(['name' => 'Grandma Rose']);
    $memberships->add($grandma, $realm, RealmRole::ReaderOwn, 'grandmother');
    Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $sam->id]);

    $page = $this->actingAs($admin)->get('/admin/users');

    $page->assertOk()
        ->assertSeeInOrder(['Sam Contributor', 'brother', 'Contributor', 'Password'])
        ->assertSeeInOrder(['Grandma Rose', 'grandmother', 'No login', 'Invite to sign in'])
        ->assertSee('Never');
    expect(substr_count($page->getContent(), 'Invite to sign in'))->toBe(1);
});

it('shows no controls for a realm admin on their own row or a global admin row', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->create(['name' => 'Ada Realmadmin']);
    $memberships = app(MembershipManager::class);
    $memberships->add($admin, $realm, RealmRole::RealmAdmin);
    $global = User::factory()->create(['name' => 'Gina Global', 'is_global_admin' => true]);
    $memberships->add($global, $realm, RealmRole::Contributor);

    $page = $this->actingAs($admin)->get('/admin/users');

    $page->assertOk()->assertSee('Ada Realmadmin')->assertSee('Gina Global')
        ->assertDontSee('Change role')->assertDontSee('>Remove<', false)
        ->assertDontSee('Invite to sign in');
});

it('shows the controls to a global admin on every row, including their own', function () {
    $realm = Realm::factory()->create();
    $global = User::factory()->create(['is_global_admin' => true]);
    app(MembershipManager::class)->add($global, $realm, RealmRole::RealmAdmin);
    $sam = User::factory()->create();
    app(MembershipManager::class)->add($sam, $realm, RealmRole::Contributor);

    $page = $this->actingAs($global)->get('/admin/users');

    expect(substr_count($page->getContent(), 'Change role'))->toBe(2);
});
