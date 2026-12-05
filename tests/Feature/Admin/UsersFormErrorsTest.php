<?php

use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A realm admin posting a 256-character name to one of the two forms, with the page that follows the redirect.
 */
function postLongName(object $test, string $url, array $extra = []): string
{
    $admin = User::factory()->create();
    app(MembershipManager::class)->add($admin, Realm::factory()->create(), RealmRole::RealmAdmin);

    return $test->actingAs($admin)->from('/admin/users')->followingRedirects()
        ->post($url, ['name' => str_repeat('a', 256), 'relation' => 'Sister'] + $extra)
        ->assertOk()->getContent();
}

it('shows the add-person error and kept values only on the add-person form', function () {
    $html = postLongName($this, '/admin/users/members');

    expect($html)->toMatch('/<p class="form__error" id="subject-name-error" role="alert">/')
        ->and($html)->toContain('id="subject-name"')
        ->and($html)->toMatch('/id="subject-name"[^>]*aria-invalid="true"[^>]*aria-describedby="subject-name-error"/')
        ->and($html)->toContain('value="'.str_repeat('a', 256).'"')
        ->and($html)->toContain('value="Sister"')
        ->and($html)->not->toContain('invite-name-error')
        ->and(substr_count($html, 'class="form__error"'))->toBe(1);
});

it('shows the invite error and kept values only on the invite form', function () {
    $html = postLongName($this, '/admin/users/invitations', ['role' => RealmRole::ReaderAll->value]);

    expect($html)->toMatch('/<p class="form__error" id="invite-name-error" role="alert">/')
        ->and($html)->toMatch('/id="invite-name"[^>]*aria-invalid="true"[^>]*aria-describedby="invite-name-error"/')
        ->and($html)->toContain('value="'.str_repeat('a', 256).'"')
        ->and($html)->toContain('value="Sister"')
        ->and($html)->toMatch('/<option value="reader_all" selected>/')
        ->and($html)->not->toContain('subject-name-error')
        ->and(substr_count($html, 'class="form__error"'))->toBe(1);
});

it('keeps the posted values out of the form that was not submitted', function (string $url, array $extra, string $otherField) {
    $html = postLongName($this, $url, $extra);

    expect($html)->toMatch('/id="'.$otherField.'"[^>]*value=""/');
})->with([
    'add-person posted' => ['/admin/users/members', [], 'invite-name'],
    'invite posted' => ['/admin/users/invitations', ['role' => RealmRole::ReaderAll->value], 'subject-name'],
]);
