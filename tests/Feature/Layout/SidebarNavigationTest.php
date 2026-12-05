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

test('the sidebar of a contributor has the realm group and no Admin heading', function () {
    $html = $this->actingAs(ReviewScreens::member($this->realm))->get('/')->assertOk()->getContent();

    expect($html)->toContain('This realm')->and($html)->not->toContain('>Admin<');
});

test('the sidebar of a global admin lists the admin group after the realm group', function () {
    $admin = User::factory()->globalAdmin()->create();
    app(ActiveRealmSwitcher::class)->switch($admin, $this->realm);

    $html = $this->actingAs($admin->refresh())->get('/')->assertOk()->getContent();

    expect(strpos($html, 'This realm'))->toBeLessThan(strpos($html, '>Admin<'))
        ->and(strpos($html, '>Admin<'))->toBeLessThan(strpos($html, 'Graph console'));
});

test('Security, Data and Sign out sit in the account area after the other groups', function () {
    $html = $this->actingAs(ReviewScreens::member($this->realm))->get('/')->getContent();

    $account = strpos($html, 'shell__nav-group--account');

    expect($account)->toBeGreaterThan(strpos($html, 'People and facts'))
        ->and(strpos($html, 'Security', $account))->not->toBeFalse()
        ->and(strpos($html, 'Data', $account))->not->toBeFalse()
        ->and(strpos($html, 'Sign out', $account))->not->toBeFalse();
});

test('the header carries no Sign out form, which lives in the sidebar account area and on the menu page', function () {
    $html = $this->actingAs(ReviewScreens::member($this->realm))->get('/')->getContent();

    $header = substr($html, strpos($html, '<header'), strpos($html, '</header>') - strpos($html, '<header'));

    expect($header)->not->toContain('Sign out')
        ->and($html)->not->toContain('shell__signout');
});

test('the header and the navigation share one sidebar container so they scroll together on desktop', function () {
    $html = $this->actingAs(ReviewScreens::member($this->realm))->get('/')->getContent();

    expect($html)->toMatch('#<div class="shell__sidebar">\s*<header class="shell__header">.*</header>\s*<nav class="shell__nav".*</nav>\s*</div>\s*<nav class="shell__tabbar"#s');
});
