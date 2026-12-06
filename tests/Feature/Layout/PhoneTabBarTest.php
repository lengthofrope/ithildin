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
 * The hrefs and labels of the links inside the phone tab bar.
 *
 * @return array<int, string>
 */
function tabBarLabels(string $html): array
{
    preg_match('/<nav class="shell__tabbar".*?<\/nav>/s', $html, $bar);
    preg_match_all('/<a [^>]*>(.*?)<\/a>/s', $bar[0] ?? '', $links);

    return array_map(fn (string $inner) => trim(strip_tags(preg_replace('/<svg.*?<\/svg>/s', '', $inner))), $links[1]);
}

test('the phone bar of a contributor has the four tabs and More', function () {
    $html = $this->actingAs(ReviewScreens::member($this->realm))->get('/')->assertOk()->getContent();

    expect(tabBarLabels($html))->toBe(['Capture', 'Review', 'Ask', 'Import', 'More'])
        ->and($html)->toContain('href="'.route('menu').'"');
});

test('the phone bar of a global admin still has exactly five links', function () {
    $admin = User::factory()->globalAdmin()->create();
    app(ActiveRealmSwitcher::class)->switch($admin, $this->realm);

    $html = $this->actingAs($admin->refresh())->get('/')->assertOk()->getContent();

    expect(tabBarLabels($html))->toBe(['Capture', 'Review', 'Ask', 'Import', 'More']);
});

test('a guest gets no Sign out in the More sheet template', function () {
    $html = $this->get('/offline')->assertOk()->getContent();

    expect($html)->not->toContain('Sign out');
});
