<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->withoutVite());

it('offers a CSRF protected sign-out form in the signed-in app shell', function () {
    $this->actingAs(User::factory()->create());

    $html = $this->get('/account/security')->assertOk()->getContent();

    expect($html)->toMatch('#<form[^>]*method="POST"[^>]*action="'.preg_quote(route('logout'), '#').'"[^>]*>\s*<input type="hidden" name="_token"#')
        ->and($html)->toMatch('#<button[^>]*type="submit"[^>]*>.*Sign out.*</button>#s');
});

it('leaves the sign-out form out of the offline page, which the service worker caches with a session token', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/offline')
        ->assertOk()
        ->assertDontSee('action="'.route('logout').'"', false);
});
