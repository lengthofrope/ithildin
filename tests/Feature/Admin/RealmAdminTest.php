<?php

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lists every realm for a global admin and marks their default', function () {
    $admin = User::factory()->globalAdmin()->create();
    $music = Realm::factory()->create(['name' => 'Music']);
    Realm::factory()->create(['name' => 'Movies']);
    app(MembershipManager::class)->add($admin, $music, RealmRole::RealmAdmin);

    $this->actingAs($admin)->get('/admin/realms')
        ->assertOk()
        ->assertSeeText('Music')
        ->assertSeeText('Movies')
        ->assertSeeText('Default realm');
});

it('refuses the realm admin screen to a user who is not a global admin', function () {
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, Realm::factory()->create(['name' => 'Secret']), RealmRole::RealmAdmin);

    $this->actingAs($user)->get('/admin/realms')->assertForbidden();
});

it('sends a guest to sign in', function () {
    $this->get('/admin/realms')->assertRedirect('/login');
});

it('creates a realm and makes the admin its realm admin', function () {
    $admin = User::factory()->globalAdmin()->create();

    $this->actingAs($admin)->post('/admin/realms', ['name' => 'Family'])
        ->assertRedirect('/admin/realms');

    $realm = Realm::firstWhere('name', 'Family');
    expect(RealmMembership::where('realm_id', $realm->id)->where('user_id', $admin->id)->value('role'))
        ->toBe(RealmRole::RealmAdmin);
});

it('refuses to create a realm for a non-admin or with a duplicate name', function () {
    $this->actingAs(User::factory()->create())->post('/admin/realms', ['name' => 'Family'])->assertForbidden();
    expect(Realm::count())->toBe(0);

    Realm::factory()->create(['name' => 'Family']);
    $this->actingAs(User::factory()->globalAdmin()->create())
        ->from('/admin/realms')
        ->post('/admin/realms', ['name' => 'Family'])
        ->assertRedirect('/admin/realms')
        ->assertSessionHasErrorsIn('createRealm', 'name');
    expect(Realm::count())->toBe(1);
});

it('renames a realm and refuses a name used by another realm', function () {
    $admin = User::factory()->globalAdmin()->create();
    $music = Realm::factory()->create(['name' => 'Music']);
    Realm::factory()->create(['name' => 'Movies']);

    $this->actingAs($admin)->patch("/admin/realms/{$music->id}", ['name' => 'Albums'])
        ->assertRedirect('/admin/realms');
    expect($music->fresh()->name)->toBe('Albums');

    $this->actingAs($admin)->from('/admin/realms')
        ->patch("/admin/realms/{$music->id}", ['name' => 'Movies'])
        ->assertSessionHasErrorsIn("renameRealm{$music->id}", 'name');
    expect($music->fresh()->name)->toBe('Albums');
});

it('refuses renaming for a non-admin', function () {
    $realm = Realm::factory()->create(['name' => 'Music']);

    $this->actingAs(User::factory()->create())->patch("/admin/realms/{$realm->id}", ['name' => 'Hacked'])->assertForbidden();
    expect($realm->fresh()->name)->toBe('Music');
});

it('moves the own default realm between memberships', function () {
    $user = User::factory()->create();
    $music = Realm::factory()->create(['name' => 'Music']);
    $movies = Realm::factory()->create(['name' => 'Movies']);
    $memberships = app(MembershipManager::class);
    $memberships->add($user, $music, RealmRole::Contributor);
    $memberships->add($user, $movies, RealmRole::Contributor);

    $this->actingAs($user)->from('/admin/realms')
        ->put('/realm/default', ['realm_id' => $movies->id])
        ->assertRedirect('/admin/realms');

    expect(RealmMembership::where('user_id', $user->id)->where('is_default', true)->sole()->realm_id)->toBe($movies->id);
});

it('refuses a default realm the user is not a member of and keeps the current default', function () {
    $user = User::factory()->create();
    $music = Realm::factory()->create(['name' => 'Music']);
    app(MembershipManager::class)->add($user, $music, RealmRole::Contributor);
    $strangers = Realm::factory()->create(['name' => 'Strangers']);

    $this->actingAs($user)->put('/realm/default', ['realm_id' => $strangers->id])->assertForbidden();

    expect(RealmMembership::where('user_id', $user->id)->where('is_default', true)->sole()->realm_id)->toBe($music->id);
});

it('shows a duplicate create error at the create field and keeps the typed name', function () {
    Realm::factory()->create(['name' => 'Family']);
    $admin = User::factory()->globalAdmin()->create();

    $this->actingAs($admin)->from('/admin/realms')->followingRedirects()
        ->post('/admin/realms', ['name' => 'Family'])
        ->assertSee('id="new-realm-name" name="name" type="text" maxlength="255" value="Family"', false)
        ->assertSee('id="new-realm-error"', false);
});

it('shows a blank rename error at that realm only and keeps the other realms untouched', function () {
    $admin = User::factory()->globalAdmin()->create();
    $music = Realm::factory()->create(['name' => 'Music']);
    $movies = Realm::factory()->create(['name' => 'Movies']);

    $this->actingAs($admin)->from('/admin/realms')->followingRedirects()
        ->patch("/admin/realms/{$movies->id}", ['name' => ''])
        ->assertSee("id=\"realm-error-{$movies->id}\"", false)
        ->assertDontSee("id=\"realm-error-{$music->id}\"", false)
        ->assertDontSee('id="new-realm-error"', false);
});

it('shows an empty state instead of an empty list when a global admin has no realms yet', function () {
    $admin = User::factory()->globalAdmin()->create();

    $this->actingAs($admin)->get('/admin/realms')
        ->assertOk()
        ->assertSeeText('No realms yet')
        ->assertSeeText('Create the first one with the form beside this list')
        ->assertDontSee('account__list', false)
        ->assertSeeText('Create a realm');
});

it('does not show the empty state once a realm exists', function () {
    $admin = User::factory()->globalAdmin()->create();
    Realm::factory()->create(['name' => 'Music']);

    $this->actingAs($admin)->get('/admin/realms')
        ->assertOk()
        ->assertDontSeeText('No realms yet.');
});
