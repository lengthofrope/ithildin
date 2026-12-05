<?php

use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\SourceGateway;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ithildin.enrichment.contact', 'admin@example.test');
    config()->set('ithildin.enrichment.rate.musicbrainz', ['attempts' => 100, 'seconds' => 1]);

    $admin = User::factory()->globalAdmin()->create();
    $settings = app(EnrichmentSettings::class);
    $settings->enable($admin);
    $settings->setKey($admin, EnrichmentSource::Discogs, 'discogs-secret-token');
    $settings->setKey($admin, EnrichmentSource::Tmdb, 'tmdb-secret-token');

    foreach (EnrichmentSource::cases() as $source) {
        $settings->enableSource($admin, $source);
    }

    $this->realm = Realm::factory()->create();
    $mara = User::factory()->create(['name' => 'Mara Velden']);
    $this->note = Note::factory()->private()->create([
        'realm_id' => $this->realm->id,
        'author_id' => $mara->id,
        'text' => 'Mara wants the Juno-60 for her birthday',
    ]);

    $this->graph()->run(
        "CREATE (p:Person {id: 'p-mara', realm_id: \$realm, name: 'Mara Velden', aliases: ['Maartje']})
        CREATE (w:Work {id: 'w-juno', realm_id: \$realm, title: 'Juno-60 Sessions', kind: 'album',
            external_ids: ['discogs:249504', 'tmdb:movie/550', 'musicbrainz:0f3c2e4a-1b2c-4d5e-8f90-123456789abc']})
        CREATE (a:Artist {id: 'a-1', realm_id: \$realm, name: 'Secret Basement Band', external_ids: ['musicbrainz:a1b2c3d4-0000-1111-2222-333344445555']})
        CREATE (p)-[:WANTS {realm_id: \$realm, visibility: 'private', source_note_id: \$note, origin: 'user', note: 'for her birthday'}]->(w)
        CREATE (a)-[:MADE {realm_id: \$realm, visibility: 'private', source_note_id: \$note, origin: 'user'}]->(w)",
        ['realm' => $this->realm->id, 'note' => (string) $this->note->id],
    );

    Http::fake(['*' => Http::response(['ok' => true])]);
});

/**
 * Every lookup the source clients make, for every external id the fixture graph holds.
 */
function lookUpEveryExternalId(Realm $realm): void
{
    $gateway = app(SourceGateway::class);
    $rows = test()->graph()->run('MATCH (n) WHERE n.realm_id = $realm AND n.external_ids IS NOT NULL UNWIND n.external_ids AS key RETURN key', ['realm' => $realm->id]);

    foreach ($rows as $row) {
        [$source, $id] = explode(':', $row->get('key'), 2);

        match ($source) {
            'discogs' => $gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', $id),
            'tmdb' => $gateway->get($realm, EnrichmentSource::Tmdb, 'movie', '/3/movie/{id}', str_replace('movie/', '', $id), ['append_to_response' => 'credits']),
            'musicbrainz' => [
                $gateway->get($realm, EnrichmentSource::MusicBrainz, 'release', '/ws/2/release/{id}', $id, ['inc' => 'artist-credits+labels+genres', 'fmt' => 'json']),
                $gateway->get($realm, EnrichmentSource::MusicBrainz, 'recording', '/ws/2/recording/{id}', $id, ['inc' => 'artist-credits+releases+genres', 'fmt' => 'json']),
                $gateway->get($realm, EnrichmentSource::MusicBrainz, 'artist', '/ws/2/artist/{id}', $id, ['inc' => 'genres', 'fmt' => 'json']),
            ],
        };
    }
}

it('sends nothing but the external ids: no note text, names, facts or keys in url, query, headers or body', function () {
    lookUpEveryExternalId($this->realm);

    $forbidden = ['Mara', 'Maartje', 'Velden', 'Juno-60', 'birthday', 'Secret Basement', 'WANTS', 'private', 'p-mara', 'w-juno', (string) $this->note->id];
    $recorded = Http::recorded();

    expect($recorded)->toHaveCount(8);

    foreach ($recorded as [$request]) {
        /** @var Request $request */
        $headers = collect($request->headers())->map(fn (array $values, string $name) => $name.': '.implode(', ', $values))->implode("\n");
        $outgoing = $request->url()."\n".$headers."\n".$request->body();

        expect($request->method())->toBe('GET')
            ->and($request->body())->toBe('')
            ->and($request->url())->not->toContain('secret-token');

        foreach ($forbidden as $value) {
            expect(str_contains($outgoing, $value))->toBeFalse("Request to {$request->url()} contains [{$value}].");
        }
    }
});
