<?php

use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Eval\EvalFixtureLoader;
use App\Models\Enrichment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    $this->owner = User::factory()->globalAdmin()->create();
    $this->loader = app(EvalFixtureLoader::class);
    $this->realm = $this->loader->load($this->owner);
});

/**
 * The rows of a Cypher query on the test graph as arrays.
 *
 * @param array<string, mixed> $parameters
 * @return list<array<string, mixed>>
 */
function enrichmentFixtureRows(string $cypher, array $parameters = []): array
{
    $rows = [];

    foreach (test()->graph()->run($cypher, $parameters) as $row) {
        $rows[] = $row->toArray();
    }

    return $rows;
}

it('enriches the Eval works from recorded answers with enrichment switched off and nothing sent', function () {
    $this->loader->loadGraph($this->owner, $this->realm);

    Http::assertNothingSent();

    $rows = enrichmentFixtureRows(
        'MATCH (o:Organization {realm_id: $realm, name: "Warp"})-[r:RELEASED]->(w:Work) WHERE r.origin = "enrichment" RETURN w.title AS title ORDER BY title',
        ['realm' => $this->realm->id],
    );

    expect(array_column($rows, 'title'))->toBe(['Geogaddi', 'Selected Ambient Works Volume II'])
        ->and(Enrichment::where('realm_id', $this->realm->id)->where('status', 'done')->count())->toBe(Enrichment::where('realm_id', $this->realm->id)->count())
        ->and(Enrichment::where('realm_id', $this->realm->id)->count())->toBe(14);
});

it('sends nothing with enrichment and its sources switched on', function () {
    $settings = app(EnrichmentSettings::class);
    $settings->enable($this->owner);
    $settings->setKey($this->owner, EnrichmentSource::Discogs, 'discogs-secret-4444');
    $settings->enableSource($this->owner, EnrichmentSource::Discogs);
    $settings->setKey($this->owner, EnrichmentSource::Tmdb, 'tmdb-secret-5555');
    $settings->enableSource($this->owner, EnrichmentSource::Tmdb);

    $this->loader->loadGraph($this->owner, $this->realm);

    Http::assertNothingSent();

    expect(Enrichment::where('realm_id', $this->realm->id)->where('status', 'done')->count())->toBe(14)
        ->and(Enrichment::where('realm_id', $this->realm->id)->count())->toBe(14);
});

it('lets the owned records of one label share one Organization node', function () {
    $this->loader->loadGraph($this->owner, $this->realm);

    $rows = enrichmentFixtureRows(
        'MATCH (o:Organization {realm_id: $realm})-[:RELEASED]->(w:Work)-[:PART_OF]->(:Collection) RETURN o.name AS label, count(DISTINCT o) AS nodes, collect(DISTINCT w.title) AS titles ORDER BY label',
        ['realm' => $this->realm->id],
    );

    expect(array_column($rows, 'label'))->toBe(['Blue Note', 'Ninja Tune', 'Warp'])
        ->and(array_unique(array_column($rows, 'nodes')))->toBe([1]);
});

it('gives the films of q07 their directors as shared Artist nodes', function () {
    $this->loader->loadGraph($this->owner, $this->realm);

    $rows = enrichmentFixtureRows(
        'MATCH (a:Artist {realm_id: $realm, name: "Denis Villeneuve"})-[:MADE]->(w:Work) RETURN w.title AS title ORDER BY title',
        ['realm' => $this->realm->id],
    );

    expect(array_column($rows, 'title'))->toBe(['Arrival', 'Blade Runner 2049', 'Dune', 'Prisoners']);
});

it('adds nothing on a second load', function () {
    $this->loader->loadGraph($this->owner, $this->realm);
    $count = fn (): array => [
        enrichmentFixtureRows('MATCH (n {realm_id: $realm}) OPTIONAL MATCH (n)-[r]->() RETURN count(DISTINCT n) AS nodes, count(r) AS edges', ['realm' => $this->realm->id]),
        Enrichment::count(),
    ];
    $before = $count();

    $this->loader->loadGraph($this->owner, $this->realm);

    expect($count())->toBe($before);
    Http::assertNothingSent();
});
