<?php

use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentSourceUnusable;
use App\Models\User;
use App\Realms\RealmColumnAudit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('seeds one switched-off global setting and the three sources disabled without a key', function () {
    expect(DB::table('enrichment_settings')->get(['enabled'])->map(fn ($row) => (bool) $row->enabled)->all())->toBe([false])
        ->and(DB::table('enrichment_sources')->orderBy('source')->get(['source', 'enabled', 'api_key'])->map(fn ($row) => [
            $row->source, (bool) $row->enabled, $row->api_key,
        ])->all())->toBe([
            ['discogs', false, null],
            ['musicbrainz', false, null],
            ['tmdb', false, null],
        ]);
});

it('keeps both settings tables global and the realm column rule intact', function () {
    expect(config('ithildin.global_tables'))->toContain('enrichment_settings', 'enrichment_sources')
        ->and(app(RealmColumnAudit::class)->violations())->toBe([]);
});

/**
 * A fresh global admin to change the settings with.
 */
function enrichmentAdmin(): User
{
    return User::factory()->globalAdmin()->create();
}

it('refuses every change from anyone but a global admin', function (Closure $change) {
    $change(app(EnrichmentSettings::class), User::factory()->create());
})->with([
    'enable' => fn (EnrichmentSettings $settings, User $user) => $settings->enable($user),
    'disable' => fn (EnrichmentSettings $settings, User $user) => $settings->disable($user),
    'enable source' => fn (EnrichmentSettings $settings, User $user) => $settings->enableSource($user, EnrichmentSource::MusicBrainz),
    'disable source' => fn (EnrichmentSettings $settings, User $user) => $settings->disableSource($user, EnrichmentSource::Discogs),
    'set key' => fn (EnrichmentSettings $settings, User $user) => $settings->setKey($user, EnrichmentSource::Discogs, 'token'),
    'remove key' => fn (EnrichmentSettings $settings, User $user) => $settings->removeKey($user, EnrichmentSource::Discogs),
])->throws(AuthorizationException::class);

it('switches enrichment on and off globally', function () {
    $settings = app(EnrichmentSettings::class);

    $settings->enable(enrichmentAdmin());
    expect($settings->isEnabled())->toBeTrue();

    $settings->disable(enrichmentAdmin());
    expect($settings->isEnabled())->toBeFalse();
});

it('refuses to enable a source that needs a key without one', function (EnrichmentSource $source) {
    expect(fn () => app(EnrichmentSettings::class)->enableSource(enrichmentAdmin(), $source))
        ->toThrow(EnrichmentSourceUnusable::class, "{$source->label()} needs a key before it can be enabled.");

    expect(app(EnrichmentSettings::class)->record($source)->enabled)->toBeFalse();
})->with([EnrichmentSource::Discogs, EnrichmentSource::Tmdb]);

it('refuses to enable MusicBrainz without a contact for the user agent', function () {
    config(['ithildin.enrichment.contact' => null]);

    expect(fn () => app(EnrichmentSettings::class)->enableSource(enrichmentAdmin(), EnrichmentSource::MusicBrainz))
        ->toThrow(EnrichmentSourceUnusable::class, 'MusicBrainz needs a contact in ENRICHMENT_CONTACT before it can be enabled.');
});

it('enables and disables a usable source', function () {
    config(['ithildin.enrichment.contact' => 'ithildin@example.org']);
    $settings = app(EnrichmentSettings::class);

    $settings->setKey(enrichmentAdmin(), EnrichmentSource::Discogs, 'discogs-token-1234');
    $settings->enableSource(enrichmentAdmin(), EnrichmentSource::Discogs);
    $settings->enableSource(enrichmentAdmin(), EnrichmentSource::MusicBrainz);

    expect($settings->record(EnrichmentSource::Discogs)->enabled)->toBeTrue()
        ->and($settings->record(EnrichmentSource::MusicBrainz)->enabled)->toBeTrue();

    $settings->disableSource(enrichmentAdmin(), EnrichmentSource::Discogs);

    expect($settings->record(EnrichmentSource::Discogs)->enabled)->toBeFalse();
});

it('is active only when enrichment and the source are on and the source is usable', function () {
    config(['ithildin.enrichment.contact' => 'ithildin@example.org']);
    $settings = app(EnrichmentSettings::class);

    $settings->setKey(enrichmentAdmin(), EnrichmentSource::Discogs, 'discogs-token-1234');
    $settings->enableSource(enrichmentAdmin(), EnrichmentSource::Discogs);
    $settings->enableSource(enrichmentAdmin(), EnrichmentSource::MusicBrainz);

    expect($settings->isActive(EnrichmentSource::Discogs))->toBeFalse();

    $settings->enable(enrichmentAdmin());

    expect($settings->isActive(EnrichmentSource::Discogs))->toBeTrue()
        ->and($settings->isActive(EnrichmentSource::MusicBrainz))->toBeTrue()
        ->and($settings->isActive(EnrichmentSource::Tmdb))->toBeFalse();

    config(['ithildin.enrichment.contact' => null]);

    expect($settings->isActive(EnrichmentSource::MusicBrainz))->toBeFalse();
});

it('stores the key encrypted and decrypts the raw column to it', function () {
    app(EnrichmentSettings::class)->setKey(enrichmentAdmin(), EnrichmentSource::Tmdb, 'tmdb-read-token-abcd9876');

    $raw = DB::table('enrichment_sources')->where('source', 'tmdb')->value('api_key');

    expect($raw)->not->toBe('tmdb-read-token-abcd9876')
        ->and($raw)->not->toContain('abcd9876')
        ->and(Crypt::decryptString($raw))->toBe('tmdb-read-token-abcd9876');
});

it('keeps the stored key when a blank key is set', function (?string $blank) {
    $settings = app(EnrichmentSettings::class);
    $settings->setKey(enrichmentAdmin(), EnrichmentSource::Discogs, 'discogs-token-1234');

    $settings->setKey(enrichmentAdmin(), EnrichmentSource::Discogs, $blank);

    expect($settings->record(EnrichmentSource::Discogs)->api_key)->toBe('discogs-token-1234');
})->with([null, '', '   ']);

it('clears the key and disables the source on remove', function () {
    $settings = app(EnrichmentSettings::class);
    $settings->setKey(enrichmentAdmin(), EnrichmentSource::Discogs, 'discogs-token-1234');
    $settings->enableSource(enrichmentAdmin(), EnrichmentSource::Discogs);

    $settings->removeKey(enrichmentAdmin(), EnrichmentSource::Discogs);

    $record = $settings->record(EnrichmentSource::Discogs);

    expect($record->api_key)->toBeNull()
        ->and($record->enabled)->toBeFalse()
        ->and(DB::table('enrichment_sources')->where('source', 'discogs')->value('api_key'))->toBeNull();
});

it('masks the key down to at most its last four characters', function (?string $key, ?string $masked) {
    $settings = app(EnrichmentSettings::class);
    $settings->setKey(enrichmentAdmin(), EnrichmentSource::Discogs, $key);

    expect($settings->record(EnrichmentSource::Discogs)->maskedKey())->toBe($masked);
})->with([
    'long key' => ['discogs-token-1234', '••••1234'],
    'short key' => ['abcd1234', '••••'],
    'no key' => [null, null],
]);

it('never puts the key in the array or JSON form of a source', function () {
    $settings = app(EnrichmentSettings::class);
    $settings->setKey(enrichmentAdmin(), EnrichmentSource::Discogs, 'discogs-token-1234');

    $record = $settings->record(EnrichmentSource::Discogs);

    expect($record->toArray())->not->toHaveKey('api_key')
        ->and($record->toJson())->not->toContain('1234');
});

it('keeps a source that needs no key enabled when its key is removed', function () {
    config(['ithildin.enrichment.contact' => 'ithildin@example.org']);
    $settings = app(EnrichmentSettings::class);
    $settings->enableSource(enrichmentAdmin(), EnrichmentSource::MusicBrainz);

    $settings->removeKey(enrichmentAdmin(), EnrichmentSource::MusicBrainz);

    expect($settings->record(EnrichmentSource::MusicBrainz)->enabled)->toBeTrue();
});
