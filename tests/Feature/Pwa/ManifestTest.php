<?php

test('the manifest is served as a web app manifest in standalone display with the theme colours', function () {
    $response = $this->get('/manifest.webmanifest');

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toStartWith('application/manifest+json');

    $manifest = $response->json();
    expect($manifest['name'])->toBe(config('app.name'))
        ->and($manifest['display'])->toBe('standalone')
        ->and($manifest['start_url'])->toBe('/')
        ->and($manifest['scope'])->toBe('/')
        ->and($manifest['theme_color'])->toBe('#0d1216')
        ->and($manifest['background_color'])->toBe('#0d1216');
});

test('every icon in the manifest exists on disk and the set covers 192, 512 and maskable', function () {
    $icons = $this->get('/manifest.webmanifest')->json('icons');

    foreach ($icons as $icon) {
        expect(file_exists(public_path(ltrim($icon['src'], '/'))))->toBeTrue("{$icon['src']} is missing");
    }

    expect(collect($icons)->pluck('sizes')->all())->toContain('192x192', '512x512')
        ->and(collect($icons)->pluck('purpose')->all())->toContain('maskable');
});
