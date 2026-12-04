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
