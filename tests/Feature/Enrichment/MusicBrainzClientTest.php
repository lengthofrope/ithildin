<?php

use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\Exceptions\ExternalIdUnknown;
use App\Enrichment\RelatedEntity;
use App\Enrichment\Sources\MusicBrainzClient;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const MB_RECORDING = '11111111-1111-4111-8111-111111111111';
const MB_RELEASE = '22222222-2222-4222-8222-222222222222';
const MB_ARTIST = '10adbe5e-a2c0-4bf3-8249-2b4cbf6e6ca8';

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'ithildin.enrichment.contact' => 'contact@example.test',
        'ithildin.enrichment.rate.musicbrainz' => ['attempts' => 100, 'seconds' => 1],
    ]);

    $admin = User::factory()->globalAdmin()->create();
    $settings = app(EnrichmentSettings::class);
    $settings->enable($admin);
    $settings->enableSource($admin, EnrichmentSource::MusicBrainz);
});

/**
 * The decoded MusicBrainz fixture of that name.
 *
 * @return array<string, mixed>
 */
function musicBrainzFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/enrichment/musicbrainz/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The related entities keyed by label and name.
 *
 * @param  list<RelatedEntity>  $related
 * @return \Illuminate\Support\Collection<string, RelatedEntity>
 */
function mbByKey(array $related)
{
    return collect($related)->mapWithKeys(fn (RelatedEntity $entity) => ["{$entity->label}:{$entity->name}" => $entity]);
}

it('maps a recording to its artists, the label of its first release and genres', function () {
    Http::fake([
        'musicbrainz.org/ws/2/recording/*' => Http::response(musicBrainzFixture('recording')),
        'musicbrainz.org/ws/2/release/*' => Http::response(musicBrainzFixture('release-labels')),
    ]);

    $result = app(MusicBrainzClient::class)->lookup(Realm::factory()->create(), 'Work', MB_RECORDING, 'song');
    $byKey = mbByKey($result->related);

    expect($byKey['Artist:Massive Attack']->relationshipType)->toBe('MADE')
        ->and($byKey['Artist:Massive Attack']->direction)->toBe('in')
        ->and($byKey['Artist:Massive Attack']->externalIds)->toBe(['musicbrainz' => MB_ARTIST])
        ->and($byKey['Organization:Virgin']->relationshipType)->toBe('RELEASED')
        ->and($byKey['Organization:Virgin']->kind)->toBe('label')
        ->and($byKey['Organization:Virgin']->direction)->toBe('in')
        ->and($byKey['Organization:Virgin']->externalIds)->toBe(['musicbrainz' => '44444444-4444-4444-8444-444444444444'])
        ->and($byKey['Genre:trip hop']->relationshipType)->toBe('HAS_GENRE')
        ->and($byKey['Genre:trip hop']->direction)->toBe('out')
        ->and($byKey)->toHaveKey('Genre:electronic')
        ->and($result->related)->toHaveCount(4);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://musicbrainz.org/ws/2/recording/'.MB_RECORDING.'?inc=artist-credits+releases+genres&fmt=json');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://musicbrainz.org/ws/2/release/'.MB_RELEASE.'?inc=labels&fmt=json');
});

it('asks one release request for a work of kind album', function () {
    Http::fake(['musicbrainz.org/*' => Http::response(musicBrainzFixture('release-album'))]);

    $result = app(MusicBrainzClient::class)->lookup(Realm::factory()->create(), 'Work', MB_RELEASE, 'album');
    $byKey = mbByKey($result->related);

    expect($byKey)->toHaveKeys(['Artist:Massive Attack', 'Organization:Virgin', 'Genre:trip hop'])
        ->and($result->related)->toHaveCount(3);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://musicbrainz.org/ws/2/release/'.MB_RELEASE.'?inc=artist-credits+labels+genres&fmt=json');
});

it('maps an artist to its genres', function () {
    Http::fake(['musicbrainz.org/*' => Http::response(musicBrainzFixture('artist'))]);

    $result = app(MusicBrainzClient::class)->lookup(Realm::factory()->create(), 'Artist', MB_ARTIST);

    expect(collect($result->related)->pluck('name')->all())->toBe(['trip hop', 'downtempo'])
        ->and(collect($result->related)->pluck('relationshipType')->unique()->all())->toBe(['HAS_GENRE'])
        ->and(collect($result->related)->pluck('label')->unique()->all())->toBe(['Genre']);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://musicbrainz.org/ws/2/artist/'.MB_ARTIST.'?inc=genres&fmt=json');
});

it('sends only inc and fmt, the contact in the user agent and nothing of the work or the realm', function () {
    Http::fake([
        'musicbrainz.org/ws/2/recording/*' => Http::response(musicBrainzFixture('recording')),
        'musicbrainz.org/ws/2/release/*' => Http::response(musicBrainzFixture('release-labels')),
    ]);
    $realm = Realm::factory()->create(['name' => 'Private Family Realm']);

    app(MusicBrainzClient::class)->lookup($realm, 'Work', MB_RECORDING, 'song');

    Http::assertSent(function (Request $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        expect(array_keys($query))->toBe(['inc', 'fmt'])
            ->and($request->method())->toBe('GET')
            ->and($request->body())->toBe('')
            ->and($request->header('User-Agent')[0])->toContain('contact@example.test')
            ->and(json_encode($request->headers()))->not->toContain('Private Family Realm')
            ->and(json_encode($request->headers()))->not->toContain('Teardrop');

        return true;
    });
});

it('returns no label and makes one request for a recording without releases', function () {
    Http::fake(['musicbrainz.org/*' => Http::response(musicBrainzFixture('recording-no-releases'))]);

    $result = app(MusicBrainzClient::class)->lookup(Realm::factory()->create(), 'Work', MB_RECORDING, 'song');

    expect(collect($result->related)->where('label', 'Organization')->all())->toBe([])
        ->and($result->related)->toHaveCount(1);

    Http::assertSentCount(1);
});

it('refuses an id that is not a uuid without a request', function () {
    Http::fake();

    try {
        app(MusicBrainzClient::class)->lookup(Realm::factory()->create(), 'Work', '../etc/passwd', 'song');
    } finally {
        Http::assertNothingSent();
    }
})->throws(ExternalIdUnknown::class);

it('supports works and artists', function () {
    $client = app(MusicBrainzClient::class);

    expect($client->supports('Work'))->toBeTrue()
        ->and($client->supports('Artist'))->toBeTrue()
        ->and($client->supports('Organization'))->toBeFalse()
        ->and($client->supports('Genre'))->toBeFalse();
});

it('drops credits and labels with a name that is not text or an id that is no mbid, with a reason', function () {
    Http::fake(['musicbrainz.org/*' => Http::response([
        'id' => MB_RELEASE,
        'artist-credit' => [
            ['artist' => ['id' => MB_ARTIST, 'name' => ['a']]],
            ['artist' => ['id' => '', 'name' => 'Nobody']],
            ['artist' => ['id' => MB_ARTIST, 'name' => 'Massive Attack']],
        ],
        'label-info' => [
            ['label' => ['id' => 'not-a-uuid', 'name' => 'Fake']],
            ['label' => ['id' => '44444444-4444-4444-8444-444444444444', 'name' => []]],
        ],
        'genres' => [['name' => ['x']], ['name' => 'trip hop']],
    ])]);

    $result = app(MusicBrainzClient::class)->lookup(Realm::factory()->create(), 'Work', MB_RELEASE, 'album');

    expect(collect($result->related)->pluck('name')->all())->toBe(['Massive Attack', 'trip hop'])
        ->and($result->dropped)->toBe([
            'artist without an id or name',
            'artist without an id or name',
            'label without an id or name',
            'label without an id or name',
        ]);
});

it('keeps a label that a release lists with several catalog numbers once', function () {
    $label = ['id' => '44444444-4444-4444-8444-444444444444', 'name' => 'Virgin'];
    Http::fake(['musicbrainz.org/*' => Http::response([
        'id' => MB_RELEASE,
        'label-info' => [['catalog-number' => 'CDV2800', 'label' => $label], ['catalog-number' => '7243 8 45599 2 6', 'label' => $label]],
        'genres' => [['name' => 'trip hop'], ['name' => 'trip hop']],
    ])]);

    $result = app(MusicBrainzClient::class)->lookup(Realm::factory()->create(), 'Work', MB_RELEASE, 'album');

    expect(collect($result->related)->pluck('name')->all())->toBe(['Virgin', 'trip hop']);
});

it('keeps the artists and genres of a recording when its release is unknown', function () {
    Http::fake([
        'musicbrainz.org/ws/2/recording/*' => Http::response(musicBrainzFixture('recording')),
        'musicbrainz.org/ws/2/release/*' => Http::response(['error' => 'Not Found'], 404),
    ]);

    $result = app(MusicBrainzClient::class)->lookup(Realm::factory()->create(), 'Work', MB_RECORDING, 'song');

    expect(collect($result->related)->pluck('name')->all())->toBe(['Massive Attack', 'trip hop', 'electronic'])
        ->and($result->dropped)->toBe(['label of an unknown release']);
});

it('takes the label from the earliest dated release of a recording', function () {
    $recording = musicBrainzFixture('recording');
    $recording['releases'] = [
        ['id' => '33333333-3333-4333-8333-333333333333', 'title' => 'Collected', 'date' => '2006-03-27'],
        ['id' => '55555555-5555-4555-8555-555555555555', 'title' => 'Undated'],
        ['id' => MB_RELEASE, 'title' => 'Mezzanine', 'date' => '1998-04-20'],
    ];
    Http::fake([
        'musicbrainz.org/ws/2/recording/*' => Http::response($recording),
        'musicbrainz.org/ws/2/release/*' => Http::response(musicBrainzFixture('release-labels')),
    ]);

    app(MusicBrainzClient::class)->lookup(Realm::factory()->create(), 'Work', MB_RECORDING, 'song');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://musicbrainz.org/ws/2/release/'.MB_RELEASE.'?inc=labels&fmt=json');
});
