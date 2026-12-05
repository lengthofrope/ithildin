<?php

use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\Exceptions\SourceResponseInvalid;
use App\Enrichment\RelatedEntity;
use App\Enrichment\Sources\DiscogsClient;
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
    $settings->setKey($admin, EnrichmentSource::Discogs, 'discogs-secret-9999');
    $settings->enableSource($admin, EnrichmentSource::Discogs);
});

/**
 * The decoded Discogs fixture of that name.
 *
 * @return array<string, mixed>
 */
function discogsFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/enrichment/discogs/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
}

it('maps a release to its artists, labels, genres and styles', function () {
    Http::fake(['api.discogs.com/*' => Http::response(discogsFixture('release-249504'))]);

    $result = app(DiscogsClient::class)->lookup(Realm::factory()->create(), 'Work', '249504', 'album');

    $byKey = collect($result->related)->mapWithKeys(fn (RelatedEntity $entity) => ["{$entity->label}:{$entity->name}" => $entity]);

    expect($byKey['Artist:Oasis']->relationshipType)->toBe('MADE')
        ->and($byKey['Artist:Oasis']->direction)->toBe('in')
        ->and($byKey['Artist:Oasis']->externalIds)->toBe(['discogs' => '3040'])
        ->and($byKey['Organization:Creation Records']->relationshipType)->toBe('RELEASED')
        ->and($byKey['Organization:Creation Records']->kind)->toBe('label')
        ->and($byKey['Organization:Creation Records']->externalIds)->toBe(['discogs' => '2294'])
        ->and($byKey['Organization:Creation Records']->direction)->toBe('in')
        ->and($byKey['Genre:Rock']->relationshipType)->toBe('HAS_GENRE')
        ->and($byKey['Genre:Rock']->direction)->toBe('out')
        ->and($byKey['Genre:Rock']->externalIds)->toBe([])
        ->and($byKey)->toHaveKeys(['Genre:Britpop', 'Genre:Indie Rock']);

    expect(collect($result->related)->where('label', 'Genre')->count())->toBe(3);
});

it('returns extra artists with their role as the relationship type', function () {
    Http::fake(['api.discogs.com/*' => Http::response(discogsFixture('release-249504'))]);

    $result = app(DiscogsClient::class)->lookup(Realm::factory()->create(), 'Work', '249504');

    $producer = collect($result->related)->first(fn (RelatedEntity $entity) => $entity->name === 'Owen Morris');
    $engineer = collect($result->related)->first(fn (RelatedEntity $entity) => $entity->name === 'Mark Coyle');

    expect($producer->relationshipType)->toBe('PRODUCED_BY')
        ->and($producer->label)->toBe('Artist')
        ->and($producer->externalIds)->toBe(['discogs' => '55555'])
        ->and($engineer->relationshipType)->toBe('ENGINEER');
});

it('asks only GET /releases/{id} with the key in the header and nothing else of the work or the realm', function () {
    Http::fake(['api.discogs.com/*' => Http::response(discogsFixture('release-249504'))]);
    $realm = Realm::factory()->create(['name' => 'Private Family Realm']);

    app(DiscogsClient::class)->lookup($realm, 'Work', '249504', 'album');

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) {
        expect($request->method())->toBe('GET')
            ->and($request->url())->toBe('https://api.discogs.com/releases/249504')
            ->and($request->body())->toBe('')
            ->and($request->header('Authorization'))->toBe(['Discogs token=discogs-secret-9999'])
            ->and($request->url())->not->toContain('?')
            ->and(json_encode($request->headers()))->not->toContain('Private Family Realm')
            ->and(json_encode($request->headers()))->not->toContain('Definitely Maybe');

        return true;
    });
});

it('supports works only', function () {
    $client = app(DiscogsClient::class);

    expect($client->supports('Work'))->toBeTrue()
        ->and($client->supports('Work', 'album'))->toBeTrue()
        ->and($client->supports('Artist'))->toBeFalse()
        ->and($client->supports('Organization'))->toBeFalse();
});

it('returns what a release without labels or genres has', function () {
    Http::fake(['api.discogs.com/*' => Http::response(discogsFixture('release-bare'))]);

    $result = app(DiscogsClient::class)->lookup(Realm::factory()->create(), 'Work', '777');

    expect($result->related)->toBe([]);
});

it('throws when the body has no id', function () {
    Http::fake(['api.discogs.com/*' => Http::response(['title' => 'No id here'])]);

    app(DiscogsClient::class)->lookup(Realm::factory()->create(), 'Work', '777');
})->throws(SourceResponseInvalid::class);

it('records an item without an id as dropped instead of failing', function () {
    $release = discogsFixture('release-bare');
    $release['labels'] = [['name' => 'No Id Label']];
    Http::fake(['api.discogs.com/*' => Http::response($release)]);

    $result = app(DiscogsClient::class)->lookup(Realm::factory()->create(), 'Work', '777');

    expect($result->related)->toBe([])
        ->and($result->dropped)->toHaveCount(1);
});

it('records artists, extra artists and labels that are not objects as dropped instead of failing', function () {
    $release = discogsFixture('release-bare');
    $release['artists'] = ['Oasis'];
    $release['extraartists'] = [42];
    $release['labels'] = [null];
    Http::fake(['api.discogs.com/*' => Http::response($release)]);

    $result = app(DiscogsClient::class)->lookup(Realm::factory()->create(), 'Work', '777');

    expect($result->related)->toBe([])
        ->and($result->dropped)->toHaveCount(3);
});

it('skips genres and styles that are not text and deduplicates them after trimming', function () {
    $release = discogsFixture('release-bare');
    $release['genres'] = ['Rock', ['nested']];
    $release['styles'] = [' Rock ', 'Britpop'];
    Http::fake(['api.discogs.com/*' => Http::response($release)]);

    $result = app(DiscogsClient::class)->lookup(Realm::factory()->create(), 'Work', '777');

    expect(collect($result->related)->pluck('name')->all())->toBe(['Rock', 'Britpop']);
});
