<?php

use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\WhatGoesOut;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['ithildin.enrichment.contact' => 'ithildin@example.org']);

    $admin = User::factory()->globalAdmin()->create();
    $settings = app(EnrichmentSettings::class);
    $settings->enable($admin);
    $settings->setKey($admin, EnrichmentSource::Discogs, 'discogs-token-1234');
    $settings->setKey($admin, EnrichmentSource::Tmdb, 'tmdb-read-token-5678');

    foreach (EnrichmentSource::cases() as $source) {
        $settings->enableSource($admin, $source);
    }
});

it('names the host, the request shapes with placeholders, the user agent and what never goes out', function (EnrichmentSource $source, array $shapes) {
    $text = app(WhatGoesOut::class)->forSource($source);

    expect($text)->toContain($source->host(), ...$shapes)
        ->toContain('User agent: Ithildin/0.1 ( ithildin@example.org )')
        ->toContain('Never note text, names of people or other facts.');
})->with([
    'Discogs' => [EnrichmentSource::Discogs, ['GET api.discogs.com/releases/{Discogs release id}']],
    'TMDB' => [EnrichmentSource::Tmdb, [
        'GET api.themoviedb.org/3/movie/{TMDB film id}?append_to_response=credits',
        'GET api.themoviedb.org/3/tv/{TMDB series id}?append_to_response=credits',
    ]],
    'MusicBrainz' => [EnrichmentSource::MusicBrainz, [
        'GET musicbrainz.org/ws/2/recording/{MusicBrainz recording id}?inc=artist-credits+releases+genres&fmt=json',
        'GET musicbrainz.org/ws/2/release/{MusicBrainz release id}?inc=artist-credits+labels+genres&fmt=json',
        'GET musicbrainz.org/ws/2/artist/{MusicBrainz artist id}?inc=genres&fmt=json',
    ]],
]);

it('says the key goes along in a header for the sources that need one, and never shows it', function () {
    $whatGoesOut = app(WhatGoesOut::class);

    expect($whatGoesOut->forSource(EnrichmentSource::Discogs))->toContain('Your Discogs key goes in the Authorization header.')
        ->not->toContain('1234')
        ->and($whatGoesOut->forSource(EnrichmentSource::Tmdb))->not->toContain('5678')
        ->and($whatGoesOut->forSource(EnrichmentSource::MusicBrainz))->not->toContain('Authorization');
});

it('leaves the contact out of the user agent when none is configured', function () {
    config(['ithildin.enrichment.contact' => null]);

    expect(app(WhatGoesOut::class)->forSource(EnrichmentSource::Discogs))->toContain('User agent: Ithildin/0.1.');
});

it('reads nothing for a source that is not active', function (Closure $switchOff) {
    $switchOff(app(EnrichmentSettings::class), User::factory()->globalAdmin()->create());

    expect(app(WhatGoesOut::class)->forSource(EnrichmentSource::Discogs))->toBe('Nothing: switched off.');
})->with([
    'globally off' => fn (EnrichmentSettings $settings, User $admin) => $settings->disable($admin),
    'source off' => fn (EnrichmentSettings $settings, User $admin) => $settings->disableSource($admin, EnrichmentSource::Discogs),
    'key removed' => fn (EnrichmentSettings $settings, User $admin) => $settings->removeKey($admin, EnrichmentSource::Discogs),
]);

it('describes per source the relationship types it adds to the graph', function (EnrichmentSource $source, array $types) {
    expect($source->description())->toContain(...$types);
})->with([
    'Discogs' => [EnrichmentSource::Discogs, ['RELEASED', 'MADE', 'HAS_GENRE']],
    'TMDB' => [EnrichmentSource::Tmdb, ['MADE', 'APPEARS_IN', 'HAS_GENRE']],
    'MusicBrainz' => [EnrichmentSource::MusicBrainz, ['RELEASED', 'MADE', 'HAS_GENRE']],
]);
