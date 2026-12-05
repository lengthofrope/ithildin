<?php

use App\Enrichment\EnrichmentCache;
use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\Exceptions\ExternalIdMalformed;
use App\Enrichment\Exceptions\ExternalIdUnknown;
use App\Enrichment\Exceptions\SourceInactive;
use App\Enrichment\Exceptions\SourceRateLimited;
use App\Enrichment\Exceptions\SourceRefused;
use App\Enrichment\Exceptions\SourceResponseInvalid;
use App\Enrichment\Exceptions\SourceUnavailable;
use App\Enrichment\SourceGateway;
use App\Models\EnrichmentCall;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ithildin.enrichment.contact', 'admin@example.test');
});

/**
 * Switch enrichment on globally and for the source, with a key for sources that need one.
 */
function activateSource(EnrichmentSource $source, string $key = 'secret-token-1234'): void
{
    $admin = User::factory()->globalAdmin()->create();
    $settings = app(EnrichmentSettings::class);

    $settings->enable($admin);

    if ($source->needsKey()) {
        $settings->setKey($admin, $source, $key);
    }

    $settings->enableSource($admin, $source);
}

/**
 * Fake every source host with a small JSON answer.
 */
function fakeSources(): void
{
    Http::fake([
        'api.discogs.com/*' => Http::response(['id' => 249504]),
        'api.themoviedb.org/*' => Http::response(['id' => 550]),
        'musicbrainz.org/*' => Http::response(['id' => 'mbid']),
    ]);
}

it('sends a GET without a body to the path with the url-encoded id and returns the decoded answer', function () {
    activateSource(EnrichmentSource::Discogs);
    fakeSources();

    $answer = app(SourceGateway::class)->get(Realm::factory()->create(), EnrichmentSource::Discogs, 'release', '/releases/{id}', '249504');

    expect($answer)->toBe(['id' => 249504]);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === 'https://api.discogs.com/releases/249504'
        && $request->body() === '');
});

it('refuses an id outside the source format before sending, so it cannot change the path or add a query', function (EnrichmentSource $source, string $template, string $id) {
    activateSource($source);
    fakeSources();

    try {
        app(SourceGateway::class)->get(Realm::factory()->create(), $source, 'lookup', $template, $id);
        $this->fail('The id was accepted.');
    } catch (ExternalIdMalformed $malformed) {
        expect($malformed->getMessage())->toContain($source->label());
        Http::assertNothingSent();
        expect(EnrichmentCall::query()->count())->toBe(0);
    }
})->with([
    'discogs traversal' => [EnrichmentSource::Discogs, '/releases/{id}', '1/../users?q=x&y'],
    'discogs letters' => [EnrichmentSource::Discogs, '/releases/{id}', 'r249504'],
    'discogs empty' => [EnrichmentSource::Discogs, '/releases/{id}', ''],
    'discogs trailing newline' => [EnrichmentSource::Discogs, '/releases/{id}', "249504\n"],
    'tmdb with kind' => [EnrichmentSource::Tmdb, '/3/movie/{id}', 'movie/550'],
    'tmdb negative' => [EnrichmentSource::Tmdb, '/3/movie/{id}', '-550'],
    'musicbrainz not a uuid' => [EnrichmentSource::MusicBrainz, '/ws/2/artist/{id}', 'mbid'],
    'musicbrainz digits' => [EnrichmentSource::MusicBrainz, '/ws/2/artist/{id}', '42'],
    'musicbrainz uuid with suffix' => [EnrichmentSource::MusicBrainz, '/ws/2/artist/{id}', '0f3c2e4a-1b2c-4d5e-8f90-123456789abc/../x'],
]);

it('accepts digits for Discogs and TMDB and a UUID for MusicBrainz', function (EnrichmentSource $source, string $template, string $id, string $url) {
    activateSource($source);
    fakeSources();

    app(SourceGateway::class)->get(Realm::factory()->create(), $source, 'lookup', $template, $id);

    Http::assertSent(fn (Request $request) => $request->url() === $url);
})->with([
    'discogs' => [EnrichmentSource::Discogs, '/releases/{id}', '249504', 'https://api.discogs.com/releases/249504'],
    'tmdb' => [EnrichmentSource::Tmdb, '/3/movie/{id}', '550', 'https://api.themoviedb.org/3/movie/550'],
    'musicbrainz lower case' => [EnrichmentSource::MusicBrainz, '/ws/2/artist/{id}', '0f3c2e4a-1b2c-4d5e-8f90-123456789abc', 'https://musicbrainz.org/ws/2/artist/0f3c2e4a-1b2c-4d5e-8f90-123456789abc'],
    'musicbrainz upper case' => [EnrichmentSource::MusicBrainz, '/ws/2/artist/{id}', '0F3C2E4A-1B2C-4D5E-8F90-123456789ABC', 'https://musicbrainz.org/ws/2/artist/0F3C2E4A-1B2C-4D5E-8F90-123456789ABC'],
]);

it('sends the user agent with the contact and the source auth header, never the key in the url', function (EnrichmentSource $source, string $path, string $id, ?string $authorization) {
    activateSource($source, 'secret-token-1234');
    fakeSources();

    app(SourceGateway::class)->get(Realm::factory()->create(), $source, 'lookup', $path, $id);

    Http::assertSent(function (Request $request) use ($authorization) {
        expect($request->header('User-Agent'))->toBe(['Ithildin/0.1 ( admin@example.test )'])
            ->and($request->header('Authorization'))->toBe($authorization === null ? [] : [$authorization])
            ->and($request->url())->not->toContain('secret-token-1234');

        return true;
    });
})->with([
    'discogs' => [EnrichmentSource::Discogs, '/releases/{id}', '42', 'Discogs token=secret-token-1234'],
    'tmdb' => [EnrichmentSource::Tmdb, '/3/movie/{id}', '42', 'Bearer secret-token-1234'],
    'musicbrainz' => [EnrichmentSource::MusicBrainz, '/ws/2/artist/{id}', '0f3c2e4a-1b2c-4d5e-8f90-123456789abc', null],
]);

it('adds only whitelisted query keys with their fixed values', function () {
    activateSource(EnrichmentSource::MusicBrainz);
    activateSource(EnrichmentSource::Tmdb);
    fakeSources();
    $realm = Realm::factory()->create();

    app(SourceGateway::class)->get($realm, EnrichmentSource::MusicBrainz, 'release', '/ws/2/release/{id}', '0f3c2e4a-1b2c-4d5e-8f90-123456789abc', ['inc' => 'artist-credits+labels+genres', 'fmt' => 'json']);
    app(SourceGateway::class)->get($realm, EnrichmentSource::Tmdb, 'movie', '/3/movie/{id}', '550', ['append_to_response' => 'credits']);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://musicbrainz.org/ws/2/release/0f3c2e4a-1b2c-4d5e-8f90-123456789abc?inc=artist-credits+labels+genres&fmt=json');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.themoviedb.org/3/movie/550?append_to_response=credits');
});

it('refuses a query key or value outside the source whitelist before sending', function (EnrichmentSource $source, array $query) {
    activateSource($source);
    fakeSources();

    try {
        app(SourceGateway::class)->get(Realm::factory()->create(), $source, 'lookup', '/x/{id}', '1', $query);
        $this->fail('The query was accepted.');
    } catch (InvalidArgumentException) {
        Http::assertNothingSent();
    }
})->with([
    'discogs takes no query' => [EnrichmentSource::Discogs, ['q' => 'Juno-60']],
    'tmdb unknown key' => [EnrichmentSource::Tmdb, ['query' => 'Mara']],
    'tmdb other value' => [EnrichmentSource::Tmdb, ['append_to_response' => 'credits,keywords']],
    'musicbrainz unknown inc' => [EnrichmentSource::MusicBrainz, ['inc' => 'aliases', 'fmt' => 'json']],
    'musicbrainz key of another source' => [EnrichmentSource::MusicBrainz, ['append_to_response' => 'credits']],
]);

it('refuses a path template with anything but the id placeholder before sending', function (string $template) {
    activateSource(EnrichmentSource::Discogs);
    fakeSources();

    try {
        app(SourceGateway::class)->get(Realm::factory()->create(), EnrichmentSource::Discogs, 'release', $template, '1');
        $this->fail('The template was accepted.');
    } catch (InvalidArgumentException) {
        Http::assertNothingSent();
    }
})->with([
    'no placeholder' => ['/releases/1'],
    'other placeholder' => ['/releases/{id}/{name}'],
    'twice' => ['/releases/{id}/{id}'],
    'query in the template' => ['/database/search?q=Mara&id={id}'],
    'absolute url' => ['https://evil.test/{id}'],
    'no leading slash' => ['releases/{id}'],
    'traversal' => ['/releases/../{id}'],
]);

it('serves a second identical call from the cache, also for another realm, without sending or logging', function () {
    activateSource(EnrichmentSource::Discogs);
    fakeSources();
    $gateway = app(SourceGateway::class);

    $first = $gateway->get(Realm::factory()->create(), EnrichmentSource::Discogs, 'release', '/releases/{id}', '249504');
    $second = $gateway->get(Realm::factory()->create(), EnrichmentSource::Discogs, 'release', '/releases/{id}', '249504');

    expect($second)->toBe($first);
    Http::assertSentCount(1);
    expect(EnrichmentCall::query()->count())->toBe(1);
});

it('sends again once the cached answer is older than cache_days', function () {
    activateSource(EnrichmentSource::Discogs);
    fakeSources();
    $gateway = app(SourceGateway::class);
    $realm = Realm::factory()->create();

    $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '249504');
    $this->travel(29)->days();
    $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '249504');
    Http::assertSentCount(1);

    $this->travel(2)->days();
    $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '249504');
    Http::assertSentCount(2);
});

it('caches per url, so another id or query is a new request', function () {
    activateSource(EnrichmentSource::Tmdb);
    fakeSources();
    $gateway = app(SourceGateway::class);
    $realm = Realm::factory()->create();

    $gateway->get($realm, EnrichmentSource::Tmdb, 'movie', '/3/movie/{id}', '550');
    $gateway->get($realm, EnrichmentSource::Tmdb, 'movie', '/3/movie/{id}', '551');
    $gateway->get($realm, EnrichmentSource::Tmdb, 'movie', '/3/movie/{id}', '550', ['append_to_response' => 'credits']);

    Http::assertSentCount(3);
});

it('logs every sent request with its realm, lookup and status', function () {
    activateSource(EnrichmentSource::Discogs);
    fakeSources();
    $realm = Realm::factory()->create();

    app(SourceGateway::class)->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '249504');

    $call = EnrichmentCall::query()->sole();
    expect($call->realm_id)->toBe($realm->id)
        ->and($call->source)->toBe(EnrichmentSource::Discogs)
        ->and($call->operation)->toBe('release')
        ->and($call->external_id)->toBe('249504')
        ->and($call->status_code)->toBe(200)
        ->and($call->succeeded)->toBeTrue();
});

it('throws SourceRateLimited with the wait once the source budget is spent, without sending', function () {
    config()->set('ithildin.enrichment.rate.discogs', ['attempts' => 2, 'seconds' => 60]);
    activateSource(EnrichmentSource::Discogs);
    fakeSources();
    $gateway = app(SourceGateway::class);
    $realm = Realm::factory()->create();

    $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '1');
    $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '2');

    try {
        $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '3');
        $this->fail('The third request was allowed.');
    } catch (SourceRateLimited $limited) {
        expect($limited->retryAfter)->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
    }

    Http::assertSentCount(2);
    expect(EnrichmentCall::query()->count())->toBe(2);
});

it('counts a request in the same step that checks the budget, so a concurrent worker cannot slip past it', function () {
    config()->set('ithildin.enrichment.rate.discogs', ['attempts' => 1, 'seconds' => 60]);
    activateSource(EnrichmentSource::Discogs);
    fakeSources();
    app()->instance(RateLimiter::class, new class(app('cache')->store()) extends RateLimiter
    {
        /**
         * Let another worker spend one request at the very moment this one counts its own.
         */
        public function increment($key, $decaySeconds = 60, $amount = 1)
        {
            parent::increment($key, $decaySeconds, $amount);

            return parent::increment($key, $decaySeconds, $amount);
        }
    });

    expect(fn () => app(SourceGateway::class)->get(Realm::factory()->create(), EnrichmentSource::Discogs, 'release', '/releases/{id}', '1'))
        ->toThrow(SourceRateLimited::class);
    Http::assertNothingSent();
});

it('refuses to send with a clear exception when the source has no complete rate config', function (?array $rate) {
    config()->set('ithildin.enrichment.rate.discogs', $rate);
    activateSource(EnrichmentSource::Discogs);
    fakeSources();

    expect(fn () => app(SourceGateway::class)->get(Realm::factory()->create(), EnrichmentSource::Discogs, 'release', '/releases/{id}', '1'))
        ->toThrow(RuntimeException::class, 'ithildin.enrichment.rate.discogs');
    Http::assertNothingSent();
})->with([
    'missing' => [null],
    'no attempts' => [['seconds' => 60]],
    'no seconds' => [['attempts' => 5]],
    'zero attempts' => [['attempts' => 0, 'seconds' => 60]],
]);

it('still serves cached answers once the budget is spent', function () {
    config()->set('ithildin.enrichment.rate.discogs', ['attempts' => 1, 'seconds' => 60]);
    activateSource(EnrichmentSource::Discogs);
    fakeSources();
    $gateway = app(SourceGateway::class);
    $realm = Realm::factory()->create();

    $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '1');

    expect($gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '1'))->toBe(['id' => 249504]);
    Http::assertSentCount(1);
});

it('keeps a budget per source', function () {
    config()->set('ithildin.enrichment.rate.discogs', ['attempts' => 1, 'seconds' => 60]);
    activateSource(EnrichmentSource::Discogs);
    activateSource(EnrichmentSource::Tmdb);
    fakeSources();
    $gateway = app(SourceGateway::class);
    $realm = Realm::factory()->create();

    $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '1');
    $gateway->get($realm, EnrichmentSource::Tmdb, 'movie', '/3/movie/{id}', '1');

    expect(fn () => $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '2'))->toThrow(SourceRateLimited::class);
    Http::assertSentCount(2);
});

it('allows a new request once the window has passed', function () {
    activateSource(EnrichmentSource::MusicBrainz);
    fakeSources();
    $gateway = app(SourceGateway::class);
    $realm = Realm::factory()->create();

    $gateway->get($realm, EnrichmentSource::MusicBrainz, 'artist', '/ws/2/artist/{id}', '0f3c2e4a-1b2c-4d5e-8f90-123456789abc');
    expect(fn () => $gateway->get($realm, EnrichmentSource::MusicBrainz, 'artist', '/ws/2/artist/{id}', 'a1b2c3d4-0000-1111-2222-333344445555'))->toThrow(SourceRateLimited::class);

    $this->travel(2)->seconds();
    $gateway->get($realm, EnrichmentSource::MusicBrainz, 'artist', '/ws/2/artist/{id}', 'a1b2c3d4-0000-1111-2222-333344445555');

    Http::assertSentCount(2);
});

it('turns a failed answer into its typed exception, logs it as a failed call and caches nothing', function (Closure $answer, string $exception, ?int $status) {
    activateSource(EnrichmentSource::Discogs);
    Http::fake(['api.discogs.com/*' => $answer]);
    $gateway = app(SourceGateway::class);
    $realm = Realm::factory()->create();

    expect(fn () => $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '249504'))->toThrow($exception);

    $call = EnrichmentCall::query()->sole();
    expect($call->succeeded)->toBeFalse()
        ->and($call->status_code)->toBe($status)
        ->and($call->error_class)->toBe($exception)
        ->and($call->error_message)->not->toContain('secret-token');

    $this->travel(2)->minutes();
    expect(fn () => $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '249504'))->toThrow($exception)
        ->and(EnrichmentCall::query()->count())->toBe(2);
})->with([
    '429' => [fn () => Http::response('', 429, ['Retry-After' => '30']), SourceRateLimited::class, 429],
    '500' => [fn () => Http::response('', 500), SourceUnavailable::class, 500],
    '503' => [fn () => Http::response('', 503), SourceUnavailable::class, 503],
    'timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out'), SourceUnavailable::class, null],
    'connection refused' => [fn () => throw new ConnectionException('cURL error 7: Failed to connect'), SourceUnavailable::class, null],
    '404' => [fn () => Http::response(['message' => 'Release not found.'], 404), ExternalIdUnknown::class, 404],
    '401' => [fn () => Http::response(['message' => 'You must authenticate.'], 401), SourceRefused::class, 401],
    '403' => [fn () => Http::response(['message' => 'Forbidden.'], 403), SourceRefused::class, 403],
    'other 4xx' => [fn () => Http::response('', 400), SourceResponseInvalid::class, 400],
    'not json' => [fn () => Http::response('<html>maintenance</html>', 200), SourceResponseInvalid::class, 200],
    'json scalar' => [fn () => Http::response('true', 200), SourceResponseInvalid::class, 200],
]);

it('does not follow a redirect to another host and treats it as an invalid answer', function (int $status) {
    activateSource(EnrichmentSource::Discogs);
    Http::fake([
        'api.discogs.com/*' => Http::response('', $status, ['Location' => 'https://evil.test/collect']),
        'evil.test/*' => Http::response(['id' => 249504]),
    ]);

    expect(fn () => app(SourceGateway::class)->get(Realm::factory()->create(), EnrichmentSource::Discogs, 'release', '/releases/{id}', '249504'))
        ->toThrow(SourceResponseInvalid::class);

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'evil.test'));
})->with([301, 302, 307, 308]);

it('passes the Retry-After of a 429 on, in seconds or as a date', function (array $headers, ?int $retryAfter) {
    activateSource(EnrichmentSource::Discogs);
    $this->freezeTime();
    Http::fake(['api.discogs.com/*' => Http::response('', 429, $headers)]);

    try {
        app(SourceGateway::class)->get(Realm::factory()->create(), EnrichmentSource::Discogs, 'release', '/releases/{id}', '1');
        $this->fail('No exception.');
    } catch (SourceRateLimited $limited) {
        expect($limited->retryAfter)->toBe($retryAfter);
    }
})->with([
    'seconds' => [['Retry-After' => '45'], 45],
    'http date' => [fn () => ['Retry-After' => now()->addSeconds(90)->toRfc7231String()], 90],
    'absent' => [[], null],
    'garbage' => [['Retry-After' => 'soon'], null],
]);

it('throws SourceInactive and sends nothing when enrichment or the source is off', function (Closure $switchOff) {
    activateSource(EnrichmentSource::Discogs);
    fakeSources();
    $switchOff(app(EnrichmentSettings::class), User::factory()->globalAdmin()->create());

    expect(fn () => app(SourceGateway::class)->get(Realm::factory()->create(), EnrichmentSource::Discogs, 'release', '/releases/{id}', '1'))
        ->toThrow(SourceInactive::class);
    Http::assertNothingSent();
    expect(EnrichmentCall::query()->count())->toBe(0);
})->with([
    'globally off' => fn (EnrichmentSettings $settings, User $admin) => $settings->disable($admin),
    'source off' => fn (EnrichmentSettings $settings, User $admin) => $settings->disableSource($admin, EnrichmentSource::Discogs),
    'key removed' => fn (EnrichmentSettings $settings, User $admin) => $settings->removeKey($admin, EnrichmentSource::Discogs),
]);

it('does not serve cached answers of a source that is switched off', function () {
    activateSource(EnrichmentSource::Discogs);
    fakeSources();
    $gateway = app(SourceGateway::class);
    $realm = Realm::factory()->create();

    $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '1');
    app(EnrichmentSettings::class)->disableSource(User::factory()->globalAdmin()->create(), EnrichmentSource::Discogs);

    expect(fn () => $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', '1'))->toThrow(SourceInactive::class);
});

it('serves cached answers in cache-only mode whatever the settings', function () {
    fakeSources();
    $gateway = app(SourceGateway::class)->cacheOnly();
    app(EnrichmentCache::class)->put(EnrichmentSource::Discogs, $gateway->url(EnrichmentSource::Discogs, '/releases/{id}', '249504'), ['id' => 249504, 'title' => 'Recorded']);

    expect($gateway->get(Realm::factory()->create(), EnrichmentSource::Discogs, 'release', '/releases/{id}', '249504'))->toBe(['id' => 249504, 'title' => 'Recorded']);
    Http::assertNothingSent();
    expect(EnrichmentCall::query()->count())->toBe(0);
});

it('throws on a cache miss in cache-only mode without sending, also when the source is active', function () {
    activateSource(EnrichmentSource::Discogs);
    fakeSources();

    expect(fn () => app(SourceGateway::class)->cacheOnly()->get(Realm::factory()->create(), EnrichmentSource::Discogs, 'release', '/releases/{id}', '1'))
        ->toThrow(SourceInactive::class);
    Http::assertNothingSent();
});

it('leaves the shared gateway sending after a cache-only copy was made', function () {
    activateSource(EnrichmentSource::Discogs);
    fakeSources();
    $gateway = app(SourceGateway::class);
    $gateway->cacheOnly();

    $gateway->get(Realm::factory()->create(), EnrichmentSource::Discogs, 'release', '/releases/{id}', '1');

    Http::assertSentCount(1);
});
