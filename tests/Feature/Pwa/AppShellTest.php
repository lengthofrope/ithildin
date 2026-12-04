<?php

beforeEach(fn () => $this->withoutVite());

test('the offline page renders inside the app shell', function () {
    $response = $this->get('/offline');

    $response->assertOk()
        ->assertSee('<header', false)
        ->assertSee('<nav', false)
        ->assertSee('rel="manifest"', false)
        ->assertSee('name="theme-color" content="#0d1216"', false)
        ->assertSee('data-realm-switcher', false)
        ->assertSeeText('offline');
});

test('the home page uses the shell with the home entry marked as current', function () {
    $this->get('/')->assertOk()->assertSee('aria-current="page"', false);
});

test('the shell has no inline styles, inline event handlers or inline scripts', function () {
    $html = $this->get('/')->getContent();

    expect($html)->not->toMatch('/\sstyle\s*=/i')
        ->and($html)->not->toMatch('/\son[a-z]+\s*=/i')
        ->and($html)->not->toMatch('/<script(?![^>]*\ssrc=)/i');
});
