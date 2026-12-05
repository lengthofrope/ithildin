<?php

use App\Enrichment\EnrichmentSource;
use App\ModelProviders\ModelRole;
use App\Models\EnrichmentCall;
use App\Models\EnrichmentSetting;
use App\Models\EnrichmentSourceRecord;
use App\Models\ModelCall;
use App\Models\ModelProvider;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->globalAdmin()->create();
    $this->realm = Realm::factory()->create(['name' => 'Music']);
    config(['ithildin.enrichment.contact' => 'admin@example.test']);
});

/**
 * The stored record of the source.
 */
function sourceRecord(EnrichmentSource $source): EnrichmentSourceRecord
{
    return EnrichmentSourceRecord::query()->where('source', $source->value)->firstOrFail();
}

it('refuses every enrichment settings route for a realm admin', function (string $method, string $uri) {
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $this->realm, RealmRole::RealmAdmin);

    $this->actingAs($user)->call($method, $uri, ['enabled' => 1])->assertForbidden();
})->with([
    ['PATCH', '/admin/enrichment/settings'],
    ['PATCH', '/admin/enrichment/settings/sources/discogs'],
]);

it('shows the panel with the notice, the switch and a checkbox with description per source', function () {
    $page = $this->actingAs($this->admin)->get('/admin/models')->assertOk();

    $page->assertSee('Only titles and external IDs go out. Never notes or personal facts.')
        ->assertSee('name="enabled"', false)
        ->assertSee(EnrichmentSource::Discogs->description())
        ->assertSee(EnrichmentSource::Tmdb->description())
        ->assertSee(EnrichmentSource::MusicBrainz->description())
        ->assertSee('Nothing: switched off.');
});

it('switches enrichment on and off globally', function () {
    $this->actingAs($this->admin)->patch('/admin/enrichment/settings', ['enabled' => '1'])->assertRedirect();
    expect(EnrichmentSetting::query()->first()->enabled)->toBeTrue();

    $this->actingAs($this->admin)->patch('/admin/enrichment/settings', ['enabled' => '0'])->assertRedirect();
    expect(EnrichmentSetting::query()->first()->enabled)->toBeFalse();
});

it('saves a key and enables the source in one request', function () {
    $this->actingAs($this->admin)
        ->patch('/admin/enrichment/settings/sources/discogs', ['enabled' => '1', 'api_key' => 'secret-token-abcd'])
        ->assertRedirect();

    $record = sourceRecord(EnrichmentSource::Discogs);

    expect($record->enabled)->toBeTrue()->and($record->api_key)->toBe('secret-token-abcd');
});

it('never puts a full key on the page, only the last four characters', function () {
    sourceRecord(EnrichmentSource::Discogs)->update(['api_key' => 'secret-token-abcd']);

    $page = $this->actingAs($this->admin)->get('/admin/models')->assertOk();

    $page->assertSee('Key saved, ends in ••••abcd')->assertDontSee('secret-token-abcd');
});

it('refuses to enable Discogs without a key and says why', function () {
    $this->actingAs($this->admin)
        ->followingRedirects()
        ->patch('/admin/enrichment/settings/sources/discogs', ['enabled' => '1'])
        ->assertSee('Discogs needs a key before it can be enabled.');

    expect(sourceRecord(EnrichmentSource::Discogs)->enabled)->toBeFalse();
});

it('keeps the stored key when the key field is blank', function () {
    sourceRecord(EnrichmentSource::Tmdb)->update(['api_key' => 'tmdb-key-1234']);

    $this->actingAs($this->admin)->patch('/admin/enrichment/settings/sources/tmdb', ['enabled' => '1', 'api_key' => ''])->assertRedirect();

    expect(sourceRecord(EnrichmentSource::Tmdb)->api_key)->toBe('tmdb-key-1234');
});

it('keeps the stored key when the key field is not text', function () {
    sourceRecord(EnrichmentSource::Tmdb)->update(['api_key' => 'tmdb-key-1234']);

    $this->actingAs($this->admin)->patch('/admin/enrichment/settings/sources/tmdb', ['api_key' => ['nested']])->assertRedirect();

    expect(sourceRecord(EnrichmentSource::Tmdb)->api_key)->toBe('tmdb-key-1234');
});

it('removes the key and switches the source off with the remove-key checkbox', function () {
    sourceRecord(EnrichmentSource::Tmdb)->update(['api_key' => 'tmdb-key-1234', 'enabled' => true]);

    $this->actingAs($this->admin)->patch('/admin/enrichment/settings/sources/tmdb', ['remove_key' => '1'])->assertRedirect();

    $record = sourceRecord(EnrichmentSource::Tmdb);

    expect($record->hasKey())->toBeFalse()->and($record->enabled)->toBeFalse();
});

it('shows the contact instead of a key field for MusicBrainz', function () {
    $page = $this->actingAs($this->admin)->get('/admin/models')->assertOk();

    $page->assertSee('admin@example.test')->assertDontSee('name="api_key" id="key-musicbrainz"', false);
});

it('tells what goes out for an active source', function () {
    sourceRecord(EnrichmentSource::Discogs)->update(['api_key' => 'secret-token-abcd', 'enabled' => true]);
    EnrichmentSetting::query()->update(['enabled' => true]);

    $this->actingAs($this->admin)->get('/admin/models')->assertSee('GET api.discogs.com/releases/{Discogs release id}');
});

it('merges the last 50 model and enrichment calls by time with enrichment rows named by role, source and operation', function () {
    $provider = ModelProvider::query()->create(['name' => 'Local', 'driver' => 'ollama', 'base_url' => 'http://ollama', 'enabled' => true, 'data_location' => 'local']);
    $model = ProviderModel::query()->create(['model_provider_id' => $provider->id, 'name' => 'llama']);

    $modelCall = ModelCall::query()->create([
        'realm_id' => $this->realm->id, 'role' => ModelRole::Query, 'operation' => 'answer',
        'model_provider_id' => $provider->id, 'provider_model_id' => $model->id, 'duration_ms' => 12, 'succeeded' => true,
    ]);
    $modelCall->forceFill(['created_at' => now()->subMinutes(10)])->save();

    $call = EnrichmentCall::query()->create([
        'realm_id' => $this->realm->id, 'source' => EnrichmentSource::Discogs, 'operation' => 'release',
        'external_id' => '123', 'status_code' => 500, 'duration_ms' => 345, 'succeeded' => false,
        'error_class' => 'App\\Enrichment\\Exceptions\\SourceUnavailable', 'error_message' => 'down',
    ]);
    $call->forceFill(['created_at' => now()->subMinute()])->save();

    $page = $this->actingAs($this->admin)->get('/admin/models')->assertOk();

    $page->assertSeeInOrder(['Enrichment', 'Discogs', 'Release lookup', '345', 'Failed', 'SourceUnavailable'])
        ->assertSeeInOrder(['Release lookup', 'llama']);
});

it('limits the merged calls to the 50 most recent', function () {
    foreach (range(1, 60) as $i) {
        EnrichmentCall::query()->create([
            'realm_id' => $this->realm->id, 'source' => EnrichmentSource::Tmdb, 'operation' => 'movie',
            'external_id' => (string) $i, 'status_code' => 200, 'duration_ms' => 5, 'succeeded' => true,
        ]);
    }

    $content = $this->actingAs($this->admin)->get('/admin/models')->getContent();

    expect(substr_count($content, 'data-call-row'))->toBe(50);
});
