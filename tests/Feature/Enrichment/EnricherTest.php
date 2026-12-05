<?php

use App\Enrichment\Enricher;
use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentSources;
use App\Enrichment\EnrichmentStatus;
use App\Enrichment\EnrichmentWrites;
use App\Enrichment\Sources\DiscogsClient;
use App\Enrichment\Sources\MusicBrainzClient;
use App\Enrichment\Sources\TmdbClient;
use App\Graph\EdgeWrite;
use App\Graph\EntitiesWritten;
use App\Graph\GraphWrite;
use App\Graph\GraphWriteRefused;
use App\Graph\GraphWriter;
use App\Graph\NodeMerge;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Enrichment;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Event::fake([EntitiesWritten::class]);
    Http::preventStrayRequests();
    Http::fake([
        'api.discogs.com/releases/1234' => Http::response(enricherFixture('discogs/release-mezzanine')),
        'api.discogs.com/releases/5678' => Http::response(enricherFixture('discogs/release-blue-lines')),
    ]);

    $this->admin = User::factory()->globalAdmin()->create();
    $settings = app(EnrichmentSettings::class);
    $settings->enable($this->admin);
    $settings->setKey($this->admin, EnrichmentSource::Discogs, 'discogs-secret-1111');
    $settings->enableSource($this->admin, EnrichmentSource::Discogs);

    $this->realm = Realm::factory()->create();
});

/**
 * A write path that refuses every write, for checking what a failed graph write leaves behind.
 */
class RefusingGraphWriter extends GraphWriter
{
    /**
     * Refuse the writes without touching the graph.
     */
    public function writeAll(iterable $writes, ?callable $prepare = null, bool $replay = false): void
    {
        throw new GraphWriteRefused('Refused for the test.');
    }
}

/**
 * An enricher whose graph writes are all refused.
 */
function refusingEnricher(): Enricher
{
    return app()->make(Enricher::class, ['writer' => app(RefusingGraphWriter::class)]);
}

/**
 * The decoded enrichment fixture at that path below tests/Fixtures/enrichment.
 *
 * @return array<string, mixed>
 */
function enricherFixture(string $path): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/enrichment/{$path}.json")), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Write a work with the external ids from an import row, owned by person ep-1, together with any extra nodes and edges.
 *
 * @param  list<string>  $externalIds  as `source:value`
 * @param  list<NodeWrite>  $nodes
 * @param  list<EdgeWrite>  $edges
 */
function enricherWork(int $realmId, string $id, string $title, array $externalIds, ?string $kind = null, array $nodes = [], array $edges = []): void
{
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $realmId,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, importRowId: 11, importBatchId: 3),
        nodes: [new NodeWrite('Person', 'ep-1', ['name' => 'Bas']), new NodeWrite('Work', $id, array_filter(['title' => $title, 'kind' => $kind, 'external_ids' => $externalIds])), ...$nodes],
        edges: [new EdgeWrite('OWNS', 'ep-1', $id), ...$edges],
    ));
}

/**
 * A queued enrichment of the node from the source and external id.
 */
function enricherRow(Realm $realm, string $nodeId, EnrichmentSource $source, string $externalId, string $label = 'Work'): Enrichment
{
    return Enrichment::create(['realm_id' => $realm->id, 'node_id' => $nodeId, 'label' => $label, 'source' => $source, 'external_id' => $externalId]);
}

/**
 * The names of the nodes of the label that have an edge of the type with the work, keyed by nothing, sorted.
 *
 * @return list<string>
 */
function enricherNeighbours(string $workId, string $type, string $label): array
{
    $naming = $label === 'Work' ? 'title' : 'name';

    return test()->graph()->run(
        "MATCH (w:Work {id: \$id})-[:`{$type}`]-(n:`{$label}`) RETURN n.{$naming} AS name ORDER BY name",
        ['id' => $workId],
    )->map(fn ($row) => $row->get('name'))->toArray();
}

it('stores one enrichment per realm, node, source and external id', function () {
    $realm = Realm::factory()->create();
    $attributes = ['realm_id' => $realm->id, 'node_id' => 'w-1', 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '249504'];

    $enrichment = Enrichment::create($attributes);

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Queued)
        ->and($enrichment->fresh()->source)->toBe(EnrichmentSource::Discogs)
        ->and(Enrichment::create([...$attributes, 'realm_id' => Realm::factory()->create()->id])->exists)->toBeTrue()
        ->and(Enrichment::create([...$attributes, 'external_id' => '249505'])->exists)->toBeTrue();

    Enrichment::create($attributes);
})->throws(UniqueConstraintViolationException::class);

it('knows every enrichment status', function () {
    expect(array_map(fn (EnrichmentStatus $status) => $status->value, EnrichmentStatus::cases()))
        ->toBe(['queued', 'running', 'done', 'failed', 'not_found', 'skipped', 'removed']);
});

it('gives the client of every source from the registry', function () {
    $sources = app(EnrichmentSources::class);

    expect($sources->client(EnrichmentSource::Discogs))->toBeInstanceOf(DiscogsClient::class)
        ->and($sources->client(EnrichmentSource::Tmdb))->toBeInstanceOf(TmdbClient::class)
        ->and($sources->client(EnrichmentSource::MusicBrainz))->toBeInstanceOf(MusicBrainzClient::class)
        ->and(app(EnrichmentSources::class))->toBe($sources);
});

it('writes the label, artists and genres of a release with enrichment provenance', function () {
    enricherWork($this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234'], 'album');
    $enrichment = enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234');

    app(Enricher::class)->enrich($enrichment);

    $enrichment->refresh();

    expect($enrichment->status)->toBe(EnrichmentStatus::Done)
        ->and($enrichment->written_at)->not->toBeNull()
        ->and(collect($enrichment->result)->pluck('name')->all())->toEqualCanonicalizing(['Massive Attack', 'Virgin', 'Electronic', 'Trip-Hop'])
        ->and($enrichment->dropped)->toHaveCount(1)
        ->and($enrichment->dropped[0])->toContain('Neil Davidge')
        ->and(enricherNeighbours('w-mezz', 'RELEASED', 'Organization'))->toBe(['Virgin'])
        ->and(enricherNeighbours('w-mezz', 'MADE', 'Artist'))->toBe(['Massive Attack'])
        ->and(enricherNeighbours('w-mezz', 'HAS_GENRE', 'Genre'))->toBe(['Electronic', 'Trip-Hop']);

    $label = test()->graph()->run("MATCH (o:Organization) RETURN o.kind AS kind, o.external_ids AS ids")->first();
    expect($label->get('kind'))->toBe('label')
        ->and($label->get('ids')->toArray())->toBe(['discogs:1003']);

    $edges = test()->graph()->run(
        "MATCH (:Work {id: 'w-mezz'})-[r]-(n) WHERE NOT n:Person RETURN r.origin AS origin, r.enrichment_source AS source, r.external_id AS external_id, r.enrichment_id AS enrichment_id, r.realm_id AS realm_id, r.valid_from AS valid_from, r.enriched_node_id AS enriched",
    );

    expect($edges)->toHaveCount(4);

    foreach ($edges as $edge) {
        expect($edge->get('origin'))->toBe('enrichment')
            ->and($edge->get('source'))->toBe('discogs')
            ->and($edge->get('external_id'))->toBe('1234')
            ->and($edge->get('enrichment_id'))->toBe($enrichment->id)
            ->and($edge->get('realm_id'))->toBe($this->realm->id)
            ->and($edge->get('valid_from'))->not->toBeNull()
            ->and($edge->get('enriched'))->toBe('w-mezz');
    }
});

it('reuses the label node when a second release on the same label is enriched', function () {
    enricherWork($this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234']);
    enricherWork($this->realm->id, 'w-blue', 'Blue Lines', ['discogs:5678']);

    app(Enricher::class)->enrich(enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234'));
    app(Enricher::class)->enrich(enricherRow($this->realm, 'w-blue', EnrichmentSource::Discogs, '5678'));

    expect(test()->graph()->run('MATCH (o:Organization) RETURN count(o) AS n')->first()->get('n'))->toBe(1)
        ->and(test()->graph()->run('MATCH (a:Artist) RETURN count(a) AS n')->first()->get('n'))->toBe(1)
        ->and(test()->graph()->run('MATCH (g:Genre {name: "Electronic"}) RETURN count(g) AS n')->first()->get('n'))->toBe(1)
        ->and(test()->graph()->run('MATCH (:Organization)-[r:RELEASED]->(:Work) RETURN count(r) AS n')->first()->get('n'))->toBe(2);
});

it('reuses an import-created label with the Discogs id and keeps its properties', function () {
    enricherWork(
        $this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234'],
        nodes: [new NodeWrite('Organization', 'o-import', ['name' => 'Virgin Records Ltd', 'aliases' => ['Virgin UK'], 'external_ids' => ['discogs:1003']])],
        edges: [new EdgeWrite('LIKES', 'ep-1', 'o-import')],
    );

    app(Enricher::class)->enrich(enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234'));

    $label = test()->graph()->run("MATCH (o:Organization) RETURN o.id AS id, o.name AS name, o.aliases AS aliases, o.kind AS kind, o.created_by_enrichment AS created")->first();

    expect(test()->graph()->run('MATCH (o:Organization) RETURN count(o) AS n')->first()->get('n'))->toBe(1)
        ->and($label->get('id'))->toBe('o-import')
        ->and($label->get('name'))->toBe('Virgin Records Ltd')
        ->and($label->get('aliases')->toArray())->toBe(['Virgin UK'])
        ->and($label->get('kind'))->toBeNull()
        ->and($label->get('created'))->toBeNull()
        ->and(enricherNeighbours('w-mezz', 'RELEASED', 'Organization'))->toBe(['Virgin Records Ltd']);
});

it('reuses an existing genre from a note by its name', function () {
    enricherWork($this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234']);
    test()->graph()->run(
        "CREATE (g:Genre {id: 'g-note', realm_id: \$realmId, name: 'Trip-hop'})-[:MENTIONED_IN {realm_id: \$realmId, source_note_id: 'n-1', visibility: 'shared', author_id: 5, origin: 'user'}]->(:Note {id: 'n-1', realm_id: \$realmId})",
        ['realmId' => $this->realm->id],
    );

    app(Enricher::class)->enrich(enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234'));

    expect(test()->graph()->run('MATCH (g:Genre) WHERE toLower(g.name) = "trip-hop" RETURN collect(g.id) AS ids')->first()->get('ids')->toArray())->toBe(['g-note'])
        ->and(enricherNeighbours('w-mezz', 'HAS_GENRE', 'Genre'))->toBe(['Electronic', 'Trip-hop']);
});

/**
 * Every node and edge of the test graph with its properties, for comparing the graph before and after.
 *
 * @return array<string, mixed>
 */
function enricherSnapshot(): array
{
    return [
        'nodes' => test()->graph()->run('MATCH (n) RETURN n.id AS id, labels(n) AS labels, properties(n) AS p ORDER BY id')->map(fn ($row) => json_encode([$row->get('id'), $row->get('labels'), $row->get('p')]))->toArray(),
        'edges' => test()->graph()->run('MATCH ()-[r]->() RETURN r.id AS id, type(r) AS type, properties(r) AS p ORDER BY id, type')->map(fn ($row) => json_encode([$row->get('id'), $row->get('type'), $row->get('p')]))->toArray(),
    ];
}

it('builds the same graph write from the stored row every time', function () {
    enricherWork($this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234']);
    $enrichment = enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234');
    app(Enricher::class)->enrich($enrichment);

    $writes = app(EnrichmentWrites::class);

    expect($writes->forEnrichment(Enrichment::find($enrichment->id)))->toEqual($writes->forEnrichment(Enrichment::find($enrichment->id)))
        ->and($writes->forEnrichment(Enrichment::find($enrichment->id))->skipWhenMissing)->toBe(['w-mezz']);
});

it('sends nothing and changes nothing when a done row is enriched again', function () {
    enricherWork($this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234']);
    $enrichment = enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234');
    app(Enricher::class)->enrich($enrichment);
    $before = enricherSnapshot();
    $row = Enrichment::find($enrichment->id)->getAttributes();

    app(Enricher::class)->enrich(Enrichment::find($enrichment->id));

    expect(enricherSnapshot())->toBe($before)
        ->and(Enrichment::find($enrichment->id)->getAttributes())->toBe($row);

    Http::assertSentCount(1);
});

it('enriches an entity merged meanwhile under its survivor', function () {
    enricherWork($this->realm->id, 'w-old', 'Mezzanine (old)', ['discogs:1234']);
    enricherWork($this->realm->id, 'w-survivor', 'Mezzanine', []);
    $enrichment = enricherRow($this->realm, 'w-old', EnrichmentSource::Discogs, '1234');
    app(NodeMerge::class)->merge($this->admin, $this->realm, 'w-survivor', 'w-old');

    app(Enricher::class)->enrich($enrichment);

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Done)
        ->and(enricherNeighbours('w-survivor', 'RELEASED', 'Organization'))->toBe(['Virgin'])
        ->and(test()->graph()->run('MATCH ()-[r {enrichment_id: $id}]-() RETURN collect(DISTINCT r.enriched_node_id) AS ids', ['id' => $enrichment->id])->first()->get('ids')->toArray())->toBe(['w-survivor']);
});

it('skips an entity that was deleted without asking the source', function () {
    $enrichment = enricherRow($this->realm, 'w-gone', EnrichmentSource::Discogs, '1234');

    app(Enricher::class)->enrich($enrichment);

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Skipped)
        ->and($enrichment->fresh()->reason)->toBe('entity_missing');

    Http::assertNothingSent();
});

it('skips an enrichment whose source is switched off without asking it', function () {
    enricherWork($this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234']);
    $enrichment = enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234');
    app(EnrichmentSettings::class)->disableSource($this->admin, EnrichmentSource::Discogs);

    app(Enricher::class)->enrich($enrichment);

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Skipped)
        ->and($enrichment->fresh()->reason)->toBe('inactive');

    Http::assertNothingSent();
});

it('skips an entity the source does not enrich', function () {
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, importRowId: 11, importBatchId: 3),
        nodes: [new NodeWrite('Person', 'ep-1', ['name' => 'Bas']), new NodeWrite('Artist', 'a-1', ['name' => 'Massive Attack', 'external_ids' => ['discogs:4321']])],
        edges: [new EdgeWrite('LIKES', 'ep-1', 'a-1')],
    ));
    $enrichment = enricherRow($this->realm, 'a-1', EnrichmentSource::Discogs, '4321', 'Artist');

    app(Enricher::class)->enrich($enrichment);

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Skipped)
        ->and($enrichment->fresh()->reason)->toBe('unsupported');

    Http::assertNothingSent();
});

it('writes the director, main cast and genres of a TMDB film', function () {
    Http::fake(['api.themoviedb.org/*' => Http::response(enricherFixture('tmdb/movie-550'))]);
    $settings = app(EnrichmentSettings::class);
    $settings->setKey($this->admin, EnrichmentSource::Tmdb, 'tmdb-secret-3333');
    $settings->enableSource($this->admin, EnrichmentSource::Tmdb);
    enricherWork($this->realm->id, 'w-fc', 'Fight Club', ['tmdb:movie/550'], 'film');
    $enrichment = enricherRow($this->realm, 'w-fc', EnrichmentSource::Tmdb, 'movie/550');

    app(Enricher::class)->enrich($enrichment);

    $director = test()->graph()->run("MATCH (a:Artist)-[:MADE]->(:Work {id: 'w-fc'}) RETURN a.name AS name, a.kind AS kind, a.external_ids AS ids")->first();

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Done)
        ->and($director->get('name'))->toBe('David Fincher')
        ->and($director->get('kind'))->toBe('director')
        ->and($director->get('ids')->toArray())->toBe(['tmdb:person/7467'])
        ->and(enricherNeighbours('w-fc', 'APPEARS_IN', 'Artist'))->toBe(['Brad Pitt', 'Edward Norton', 'Helena Bonham Carter', 'Jared Leto', 'Meat Loaf'])
        ->and(enricherNeighbours('w-fc', 'HAS_GENRE', 'Genre'))->toBe(['Drama', 'Thriller'])
        ->and(test()->graph()->run("MATCH ()-[r]->() WHERE r.enrichment_id = \$id RETURN collect(DISTINCT r.enrichment_source) AS sources, collect(DISTINCT r.external_id) AS ids", ['id' => $enrichment->id])->first()->get('ids')->toArray())->toBe(['movie/550']);
});

it('writes the artists, label and genres of a MusicBrainz recording and reuses what Discogs added by name', function () {
    config([
        'ithildin.enrichment.contact' => 'contact@example.test',
        'ithildin.enrichment.rate.musicbrainz' => ['attempts' => 100, 'seconds' => 1],
    ]);
    Http::fake([
        'musicbrainz.org/ws/2/recording/*' => Http::response(enricherFixture('musicbrainz/recording')),
        'musicbrainz.org/ws/2/release/*' => Http::response(enricherFixture('musicbrainz/release-labels')),
    ]);
    app(EnrichmentSettings::class)->enableSource($this->admin, EnrichmentSource::MusicBrainz);
    enricherWork($this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234'], 'album');
    enricherWork($this->realm->id, 'w-tear', 'Teardrop', ['musicbrainz:11111111-1111-4111-8111-111111111111'], 'song');
    app(Enricher::class)->enrich(enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234'));
    $enrichment = enricherRow($this->realm, 'w-tear', EnrichmentSource::MusicBrainz, '11111111-1111-4111-8111-111111111111');

    app(Enricher::class)->enrich($enrichment);

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Done)
        ->and(enricherNeighbours('w-tear', 'MADE', 'Artist'))->toBe(['Massive Attack'])
        ->and(enricherNeighbours('w-tear', 'RELEASED', 'Organization'))->toBe(['Virgin'])
        ->and(enricherNeighbours('w-tear', 'HAS_GENRE', 'Genre'))->toBe(['Electronic', 'trip hop'])
        ->and(test()->graph()->run('MATCH (a:Artist) RETURN count(a) AS n')->first()->get('n'))->toBe(1)
        ->and(test()->graph()->run('MATCH (o:Organization) RETURN count(o) AS n')->first()->get('n'))->toBe(1)
        ->and(collect($enrichment->fresh()->result)->where('new', true)->pluck('name')->all())->toBe(['trip hop']);
});

it('discards unsaved changes and leaves the graph as it was when the graph write is refused', function () {
    enricherWork($this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234']);
    $enrichment = enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234');
    $enrichment->update(['status' => EnrichmentStatus::Running]);
    $before = enricherSnapshot();

    expect(fn () => refusingEnricher()->enrich($enrichment))->toThrow(GraphWriteRefused::class);

    expect($enrichment->isDirty())->toBeFalse()
        ->and($enrichment->status)->toBe(EnrichmentStatus::Running)
        ->and($enrichment->fresh()->status)->toBe(EnrichmentStatus::Running)
        ->and(enricherSnapshot())->toBe($before);
});

it('stores the result, what was dropped and when it was first written before the graph write', function () {
    enricherWork($this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234']);
    $enrichment = enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234');
    $enrichment->update(['status' => EnrichmentStatus::Running]);

    expect(fn () => refusingEnricher()->enrich($enrichment))->toThrow(GraphWriteRefused::class);

    $stored = $enrichment->fresh();

    expect($stored->status)->toBe(EnrichmentStatus::Running)
        ->and(collect($stored->result)->pluck('name')->all())->toEqualCanonicalizing(['Massive Attack', 'Virgin', 'Electronic', 'Trip-Hop'])
        ->and($stored->dropped)->toHaveCount(1)
        ->and($stored->written_at)->not->toBeNull();
});

it('keeps when an enrichment was first written on a retry', function () {
    enricherWork($this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234']);
    $enrichment = enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234');
    $enrichment->update(['status' => EnrichmentStatus::Running, 'written_at' => '2026-11-01 10:00:00']);

    app(Enricher::class)->enrich($enrichment);

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Done)
        ->and($enrichment->fresh()->written_at->format('Y-m-d H:i:s'))->toBe('2026-11-01 10:00:00');
});

it('replays the stored result of a running row without asking the source again', function () {
    enricherWork($this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234']);
    $enrichment = enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234');
    app(Enricher::class)->enrich($enrichment);
    $before = enricherSnapshot();
    $stored = Enrichment::find($enrichment->id);
    Enrichment::query()->whereKey($enrichment->id)->update(['status' => EnrichmentStatus::Running]);
    Cache::flush();

    app(Enricher::class)->enrich(Enrichment::find($enrichment->id));

    $done = $enrichment->fresh();

    expect($done->status)->toBe(EnrichmentStatus::Done)
        ->and($done->result)->toBe($stored->result)
        ->and($done->dropped)->toBe($stored->dropped)
        ->and($done->written_at)->toEqual($stored->written_at)
        ->and(collect($done->result)->where('new', true)->pluck('name')->all())->toEqualCanonicalizing(['Massive Attack', 'Virgin', 'Electronic', 'Trip-Hop'])
        ->and(enricherSnapshot())->toBe($before);

    Http::assertSentCount(1);
});

it('writes enrichment edges as the system author whoever requested them', function () {
    enricherWork($this->realm->id, 'w-mezz', 'Mezzanine', ['discogs:1234']);
    $enrichment = enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234');
    $enrichment->update(['requested_by' => $this->admin->id]);

    app(Enricher::class)->enrich($enrichment);

    expect(test()->graph()->run('MATCH ()-[r {enrichment_id: $id}]->() RETURN collect(DISTINCT r.author_id) AS authors', ['id' => $enrichment->id])->first()->get('authors')->toArray())->toBe([0]);
});

it('keeps when an enrichment was first written to the microsecond', function () {
    $enrichment = enricherRow($this->realm, 'w-mezz', EnrichmentSource::Discogs, '1234');

    $enrichment->update(['written_at' => CarbonImmutable::parse('2026-11-01 10:00:00.123456')]);

    expect($enrichment->fresh()->written_at->format('Y-m-d H:i:s.u'))->toBe('2026-11-01 10:00:00.123456');
});
