<?php

use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\Exceptions\ExternalIdUnknown;
use App\Enrichment\Exceptions\SourceResponseInvalid;
use App\Enrichment\RelatedEntity;
use App\Enrichment\Sources\TmdbClient;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();

    $admin = User::factory()->globalAdmin()->create();
    $settings = app(EnrichmentSettings::class);
    $settings->enable($admin);
    $settings->setKey($admin, EnrichmentSource::Tmdb, 'tmdb-secret-token-1234');
    $settings->enableSource($admin, EnrichmentSource::Tmdb);
});

/**
 * The decoded TMDB fixture of that name.
 *
 * @return array<string, mixed>
 */
function tmdbFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/enrichment/tmdb/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
}

it('maps a film to its director, first cast by order and genres', function () {
    Http::fake(['api.themoviedb.org/*' => Http::response(tmdbFixture('movie-550'))]);

    $result = app(TmdbClient::class)->lookup(Realm::factory()->create(), 'Work', 'movie/550');

    $byKey = collect($result->related)->mapWithKeys(fn (RelatedEntity $entity) => ["{$entity->label}:{$entity->name}" => $entity]);

    expect($byKey['Artist:David Fincher']->relationshipType)->toBe('MADE')
        ->and($byKey['Artist:David Fincher']->kind)->toBe('director')
        ->and($byKey['Artist:David Fincher']->direction)->toBe('in')
        ->and($byKey['Artist:David Fincher']->externalIds)->toBe(['tmdb' => 'person/7467'])
        ->and($byKey)->not->toHaveKeys(['Artist:Jim Uhls', 'Artist:Art Linson'])
        ->and($byKey['Artist:Edward Norton']->relationshipType)->toBe('APPEARS_IN')
        ->and($byKey['Artist:Edward Norton']->kind)->toBe('actor')
        ->and($byKey['Artist:Edward Norton']->externalIds)->toBe(['tmdb' => 'person/819'])
        ->and($byKey)->toHaveKeys(['Artist:Brad Pitt', 'Artist:Helena Bonham Carter', 'Artist:Meat Loaf', 'Artist:Jared Leto'])
        ->and($byKey)->not->toHaveKey('Artist:Zach Grenier')
        ->and($byKey['Genre:Drama']->relationshipType)->toBe('HAS_GENRE')
        ->and($byKey['Genre:Drama']->direction)->toBe('out');

    expect(collect($result->related)->where('label', 'Genre')->count())->toBe(2);
});

it('honours max_cast', function () {
    config(['ithildin.enrichment.max_cast' => 2]);
    Http::fake(['api.themoviedb.org/*' => Http::response(tmdbFixture('movie-550'))]);

    $result = app(TmdbClient::class)->lookup(Realm::factory()->create(), 'Work', 'movie/550');

    expect(collect($result->related)->where('relationshipType', 'APPEARS_IN')->pluck('name')->all())
        ->toBe(['Edward Norton', 'Brad Pitt']);
});

it('maps a series to its creators, cast and genres', function () {
    Http::fake(['api.themoviedb.org/*' => Http::response(tmdbFixture('tv-1399'))]);

    $result = app(TmdbClient::class)->lookup(Realm::factory()->create(), 'Work', 'tv/1399');

    $made = collect($result->related)->where('relationshipType', 'MADE');

    expect($made->pluck('name')->all())->toBe(['David Benioff', 'D. B. Weiss'])
        ->and($made->first()->kind)->toBe('creator')
        ->and($made->first()->externalIds)->toBe(['tmdb' => 'person/9813'])
        ->and(collect($result->related)->where('relationshipType', 'APPEARS_IN')->pluck('name')->all())->toBe(['Kit Harington', 'Emilia Clarke'])
        ->and(collect($result->related)->where('label', 'Genre')->pluck('name')->all())->toBe(['Sci-Fi & Fantasy', 'Drama'])
        ->and($result->dropped)->toHaveCount(1);
});

it('asks movie and tv ids with only append_to_response=credits and the key in the header', function () {
    Http::fake(['api.themoviedb.org/*' => Http::response(tmdbFixture('movie-550'))]);
    $realm = Realm::factory()->create(['name' => 'Private Family Realm']);

    app(TmdbClient::class)->lookup($realm, 'Work', 'movie/550', 'film');
    app(TmdbClient::class)->lookup($realm, 'Work', 'tv/1399', 'series');

    Http::assertSentCount(2);
    Http::assertSent(function (Request $request) {
        expect($request->method())->toBe('GET')
            ->and($request->body())->toBe('')
            ->and($request->url())->toBeIn([
                'https://api.themoviedb.org/3/movie/550?append_to_response=credits',
                'https://api.themoviedb.org/3/tv/1399?append_to_response=credits',
            ])
            ->and($request->url())->not->toContain('api_key')
            ->and($request->header('Authorization'))->toBe(['Bearer tmdb-secret-token-1234'])
            ->and(json_encode($request->headers()))->not->toContain('Private Family Realm');

        return true;
    });
});

it('refuses other id forms without a request', function (string $id) {
    app(TmdbClient::class)->lookup(Realm::factory()->create(), 'Work', $id);

    Http::assertNothingSent();
})->with(['550', 'person/1', 'movie/', 'movie/abc', 'movie/1/2', 'movie/550?x=1', '', 'tv/-3'])
    ->throws(ExternalIdUnknown::class);

it('throws when the body has no id', function () {
    Http::fake(['api.themoviedb.org/*' => Http::response(['title' => 'No id'])]);

    app(TmdbClient::class)->lookup(Realm::factory()->create(), 'Work', 'movie/550');
})->throws(SourceResponseInvalid::class);

it('returns what a film without credits or genres has', function () {
    Http::fake(['api.themoviedb.org/*' => Http::response(['id' => 1])]);

    expect(app(TmdbClient::class)->lookup(Realm::factory()->create(), 'Work', 'movie/1')->related)->toBe([]);
});

it('supports works only', function () {
    $client = app(TmdbClient::class);

    expect($client->supports('Work'))->toBeTrue()
        ->and($client->supports('Work', 'film'))->toBeTrue()
        ->and($client->supports('Artist'))->toBeFalse();
});

it('drops people and genres whose name is not text instead of failing', function () {
    Http::fake(['api.themoviedb.org/*' => Http::response([
        'id' => 550,
        'credits' => [
            'crew' => [['id' => 7, 'job' => 'Director', 'name' => ['en' => 'X']]],
            'cast' => [['id' => 5, 'name' => ['en' => 'Y'], 'order' => 0], ['id' => 819, 'name' => 'Edward Norton', 'order' => 1]],
        ],
        'genres' => [['name' => []], ['name' => 'Drama']],
    ])]);

    $result = app(TmdbClient::class)->lookup(Realm::factory()->create(), 'Work', 'movie/550');

    expect(collect($result->related)->pluck('name')->all())->toBe(['Edward Norton', 'Drama'])
        ->and($result->dropped)->toHaveCount(2);
});

it('keeps a person listed twice in the same role once', function () {
    Http::fake(['api.themoviedb.org/*' => Http::response([
        'id' => 550,
        'credits' => [
            'crew' => [['id' => 7467, 'job' => 'Director', 'name' => 'David Fincher'], ['id' => 7467, 'job' => 'Director', 'name' => 'David Fincher']],
            'cast' => [['id' => 819, 'name' => 'Edward Norton', 'order' => 0], ['id' => 819, 'name' => 'Edward Norton', 'order' => 3]],
        ],
    ])]);

    $result = app(TmdbClient::class)->lookup(Realm::factory()->create(), 'Work', 'movie/550');

    expect(collect($result->related)->map(fn (RelatedEntity $entity) => "{$entity->relationshipType}:{$entity->name}")->all())
        ->toBe(['MADE:David Fincher', 'APPEARS_IN:Edward Norton']);
});
