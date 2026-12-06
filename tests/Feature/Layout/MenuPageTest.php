<?php

use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReviewScreens;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->realm = Realm::factory()->create();
});

/**
 * The text of the menu page's own item list, without the shell around it.
 */
function menuItems(string $html): string
{
    preg_match('/<main class="shell__content">.*?<div class="menu">.*?<\/div>/s', $html, $menu);

    return strip_tags($menu[0] ?? '');
}

test('a guest is sent to sign in instead of seeing the menu', function () {
    $this->get('/menu')->assertRedirect();
});

test('a contributor sees the non-tab realm items, the account items, Sign out and no admin item', function () {
    $html = $this->actingAs(ReviewScreens::member($this->realm))->get('/menu')->assertOk()->getContent();
    $menu = menuItems($html);

    expect($menu)->toContain('People and facts')
        ->toContain('Graph')
        ->toContain('Security')
        ->toContain('Data')
        ->toContain('Sign out')
        ->not->toContain('Users and roles')
        ->not->toContain('Graph console')
        ->not->toContain('Admin')
        ->not->toContain('Import')
        ->not->toContain('Capture');
});

test('a global admin sees every admin item', function () {
    $admin = User::factory()->globalAdmin()->create();
    app(ActiveRealmSwitcher::class)->switch($admin, $this->realm);

    $menu = menuItems($this->actingAs($admin->refresh())->get('/menu')->assertOk()->getContent());

    expect($menu)->toContain('Admin')
        ->toContain('Users and roles')
        ->toContain('Merge candidates')
        ->toContain('Realms')
        ->toContain('Realm links')
        ->toContain('Ontology')
        ->toContain('Graph console');
});
