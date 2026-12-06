<?php

use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReviewScreens;

uses(RefreshDatabase::class);

/**
 * The navigation groups as the shell receives them for the user.
 *
 * @return array<string, array<int, array<string, mixed>>>
 */
function navigationFor(User $user): array
{
    test()->actingAs($user);
    $view = view('layouts.partials.navigation');
    $view->render();

    return $view->getData()['navigation'];
}

/**
 * The labels of the items in a group.
 *
 * @return array<int, string>
 */
function labels(array $group): array
{
    return array_column($group, 'label');
}

beforeEach(function () {
    $this->realm = Realm::factory()->create();
});

test('a contributor gets the realm and account groups and no admin items', function () {
    $navigation = navigationFor(ReviewScreens::member($this->realm));

    expect(labels($navigation['realm']))->toBe(['Home', 'Review', 'Ask', 'Import', 'People and facts', 'Graph'])
        ->and(labels($navigation['account']))->toBe(['Security', 'Data'])
        ->and($navigation['admin'])->toBe([]);
});

test('a reader gets the Graph item after People and facts', function () {
    $navigation = navigationFor(ReviewScreens::member($this->realm, RealmRole::ReaderOwn));

    expect(labels($navigation['realm']))->toBe(['Home', 'Review', 'Ask', 'People and facts', 'Graph']);
});

test('a user without an active realm gets no Graph item', function () {
    expect(navigationFor(User::factory()->create())['realm'])->toBe([]);
});

test('a reader gets no Import item', function () {
    $navigation = navigationFor(ReviewScreens::member($this->realm, RealmRole::ReaderAll));

    expect(labels($navigation['realm']))->not->toContain('Import');
});

test('a realm admin gets Users and roles and Merge candidates only', function () {
    $navigation = navigationFor(ReviewScreens::member($this->realm, RealmRole::RealmAdmin));

    expect(labels($navigation['admin']))->toBe(['Users and roles', 'Merge candidates', 'Enrichment']);
});

test('a global admin gets every admin item', function () {
    $admin = User::factory()->globalAdmin()->create();
    app(ActiveRealmSwitcher::class)->switch($admin, $this->realm);

    expect(labels(navigationFor($admin->refresh())['admin']))
        ->toBe(['Users and roles', 'Merge candidates', 'Enrichment', 'Realms', 'Realm links', 'Ontology', 'Model providers', 'Graph console']);
});

test('only Home, Review, Ask and Import are phone tabs, Home labelled Capture', function () {
    $navigation = navigationFor(ReviewScreens::member($this->realm, RealmRole::RealmAdmin));

    $tabs = collect($navigation)->flatten(1)->where('tab', true);

    expect($tabs->pluck('tab_label')->all())->toBe(['Capture', 'Review', 'Ask', 'Import'])
        ->and(collect($navigation)->flatten(1)->every(fn (array $item) => isset($item['route'], $item['label'], $item['icon'], $item['tab'])))->toBeTrue();
});

test('a user without a realm only gets the account items', function () {
    $navigation = navigationFor(User::factory()->create());

    expect($navigation['realm'])->toBe([])->and($navigation['admin'])->toBe([])
        ->and(labels($navigation['account']))->toBe(['Security', 'Data']);
});

test('the Review item carries the number of open extractions as its badge', function () {
    $user = ReviewScreens::member($this->realm);
    ReviewScreens::extraction($user, $this->realm);

    $review = collect(navigationFor($user)['realm'])->firstWhere('label', 'Review');

    expect($review['badge'])->toBe(1);
});

test('a guest gets no navigation items at all', function () {
    $view = view('layouts.partials.navigation');
    $view->render();

    expect($view->getData()['navigation'])->toBe(['realm' => [], 'admin' => [], 'account' => []]);
});
