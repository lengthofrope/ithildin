<?php

use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->publicPath = sys_get_temp_dir().'/ithildin-public-'.bin2hex(random_bytes(4));
    File::makeDirectory($this->publicPath.'/build', 0777, true);
    app()->usePublicPath($this->publicPath);
});

afterEach(function () {
    File::deleteDirectory($this->publicPath);
});

test('the service worker is served from the root scope, never cached and tagged with the build id', function () {
    File::put($this->publicPath.'/build/sw.js', 'self.addEventListener("fetch", () => {});');
    File::put($this->publicPath.'/build/manifest.json', '{"a":1}');

    $response = $this->get('/sw.js');

    $response->assertOk()->assertHeader('Service-Worker-Allowed', '/');
    expect($response->headers->get('Content-Type'))->toStartWith('text/javascript')
        ->and($response->headers->get('Cache-Control'))->toContain('no-cache')
        ->and($response->getContent())->toContain('self.BUILD_ID = "'.md5('{"a":1}').'";')
        ->and($response->getContent())->toContain('addEventListener("fetch"');
});

test('the build id changes when the asset manifest changes so browsers install the new worker', function () {
    File::put($this->publicPath.'/build/sw.js', '//');

    File::put($this->publicPath.'/build/manifest.json', '{"a":1}');
    $first = $this->get('/sw.js')->getContent();

    File::put($this->publicPath.'/build/manifest.json', '{"a":2}');
    $second = $this->get('/sw.js')->getContent();

    expect($first)->not->toBe($second);
});

test('the service worker is a 404 when the frontend has not been built', function () {
    $this->get('/sw.js')->assertNotFound();
});
