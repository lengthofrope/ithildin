<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\Neo4jConnection;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Note;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Permissions\CypherCondition;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Write the user fact `Person LIKES Work` from the note, about the film `film-{note id}`.
 */
function enrichedFilmFact(Note $note, ?CarbonImmutable $validFrom = null, ?CarbonImmutable $validTo = null): string
{
    $film = "film-{$note->id}";
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $note->realm_id,
        provenance: new Provenance(
            authorId: $note->author_id,
            visibility: $note->visibility,
            sourceNoteId: $note->id,
            validFrom: $validFrom,
            validTo: $validTo,
        ),
        nodes: [
            new NodeWrite('Person', "person-{$note->id}", ['name' => "Person of {$note->id}"]),
            new NodeWrite('Work', $film, ['title' => "Film of {$note->id}"]),
        ],
        edges: [new EdgeWrite('LIKES', "person-{$note->id}", $film)],
    ));

    return $film;
}

/**
 * Write an enrichment of the film in the realm: the genre `genre-{film}` linked by `HAS_GENRE`, authored by the given user and stored with the given visibility.
 */
function enrichFilm(int $realmId, string $film, int $authorId, NoteVisibility $visibility = NoteVisibility::Private, ?CarbonImmutable $validFrom = null, ?CarbonImmutable $validTo = null): void
{
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $realmId,
        provenance: new Provenance(
            authorId: $authorId,
            visibility: $visibility,
            origin: 'enrichment',
            validFrom: $validFrom,
            validTo: $validTo,
            enrichmentId: crc32($film) % 100000,
            enrichmentSource: 'tmdb',
            externalId: '603',
            enrichedNodeId: $film,
        ),
        nodes: [new NodeWrite('Genre', "genre-{$film}", ['name' => "Genre of {$film}"], createOnly: true)],
        edges: [new EdgeWrite('HAS_GENRE', $film, "genre-{$film}")],
    ));
}

/**
 * The enriched films of the enrichment edges that pass the condition, sorted.
 *
 * @return list<string>
 */
function enrichmentEdgesPassing(CypherCondition $condition): array
{
    $rows = app(Neo4jConnection::class)->client()->run(
        "MATCH ()-[r:HAS_GENRE]->() WHERE {$condition->where} RETURN r.enriched_node_id AS film",
        $condition->parameters,
    );

    return collect($rows)->map(fn ($row) => $row->get('film'))->sort()->values()->all();
}

/**
 * The number of genre nodes that pass the node condition.
 */
function visibleGenres(CypherCondition $condition): int
{
    return app(Neo4jConnection::class)->client()->run(
        "MATCH (n:Genre) WHERE {$condition->where} RETURN count(n) AS total",
        $condition->parameters,
    )->first()->get('total');
}

/**
 * Hide the graph facts of a note the way a withdrawal does for the permission filter.
 */
function withdrawNoteFacts(Note $note): void
{
    app(Neo4jConnection::class)->client()->run(
        'MATCH ()-[r {source_note_id: $id}]-() SET r.withdrawn_at = $at',
        ['id' => $note->id, 'at' => now()->toIso8601String()],
    );
}

it('shows enrichment edges to exactly the roles that see a user fact of the enriched film', function (?RealmRole $role, bool $globalAdmin, array $expected, NoteVisibility $stored) {
    $scene = roleMatrixScene($role, $globalAdmin);
    $stranger = User::factory()->create();
    $films = [];
    foreach ($scene['notes'] as $kind => $note) {
        $films[enrichedFilmFact($note)] = $kind;
        enrichFilm($note->realm_id, "film-{$note->id}", $stranger->id, $stored);
    }

    $passing = enrichmentEdgesPassing(app(PermissionFilter::class)->cypher($scene['user'], $scene['realm'], 'r'));

    expect(collect($passing)->map(fn (string $film) => $films[$film])->sort()->values()->all())
        ->toBe(collect($expected)->sort()->values()->all());
})->with('role matrix')->with([
    'stored private' => NoteVisibility::Private,
    'stored shared' => NoteVisibility::Shared,
]);

it('hides the enrichment edges and the nodes reached only through them once the only note about the film is withdrawn', function () {
    $scene = roleMatrixScene(RealmRole::ReaderAll, false);
    $note = $scene['notes']['others shared'];
    $film = enrichedFilmFact($note);
    enrichFilm($note->realm_id, $film, $note->author_id, NoteVisibility::Shared);
    $filter = app(PermissionFilter::class);

    expect(enrichmentEdgesPassing($filter->cypher($scene['user'], $scene['realm'], 'r')))->toBe([$film])
        ->and(visibleGenres($filter->visibleNode($scene['user'], $scene['realm'], 'n')))->toBe(1);

    withdrawNoteFacts($note);

    expect(enrichmentEdgesPassing($filter->cypher($scene['user'], $scene['realm'], 'r')))->toBe([])
        ->and(visibleGenres($filter->visibleNode($scene['user'], $scene['realm'], 'n')))->toBe(0);
});

it('never passes an enrichment edge of another realm, even to its realm admin asking about this realm', function () {
    $scene = roleMatrixScene(RealmRole::RealmAdmin, false);
    $note = $scene['notes']['other realm'];
    enrichFilm($note->realm_id, enrichedFilmFact($note), $note->author_id, NoteVisibility::Shared);

    expect(enrichmentEdgesPassing(app(PermissionFilter::class)->cypher($scene['user'], $scene['realm'], 'r')))->toBe([]);
});

it('never passes a closed enrichment edge', function () {
    $scene = roleMatrixScene(RealmRole::RealmAdmin, false);
    $note = $scene['notes']['own shared'];
    enrichFilm($note->realm_id, enrichedFilmFact($note), $note->author_id, NoteVisibility::Shared, CarbonImmutable::parse('2020-01-01'), CarbonImmutable::parse('2021-01-01'));

    expect(enrichmentEdgesPassing(app(PermissionFilter::class)->cypher($scene['user'], $scene['realm'], 'r')))->toBe([]);
});

it('never passes an enrichment edge of a film that has only enrichment edges left', function () {
    $scene = roleMatrixScene(null, true);
    $note = $scene['notes']['own shared'];
    $film = enrichedFilmFact($note);
    enrichFilm($note->realm_id, $film, $note->author_id, NoteVisibility::Shared);
    app(Neo4jConnection::class)->client()->run('MATCH ({id: $film})-[r]-() WHERE r.origin <> $origin DELETE r', ['film' => $film, 'origin' => 'enrichment']);

    expect(enrichmentEdgesPassing(app(PermissionFilter::class)->cypher($scene['user'], $scene['realm'], 'r')))->toBe([]);
});

it('hides an enrichment edge at a moment before the user fact about the film held', function () {
    $scene = roleMatrixScene(RealmRole::RealmAdmin, false);
    $note = $scene['notes']['own shared'];
    $film = enrichedFilmFact($note, CarbonImmutable::parse('2020-01-01'));
    enrichFilm($note->realm_id, $film, $note->author_id, NoteVisibility::Shared, CarbonImmutable::parse('2015-01-01'));
    $filter = app(PermissionFilter::class);

    expect(enrichmentEdgesPassing($filter->cypher($scene['user'], $scene['realm'], 'r', Validity::at(CarbonImmutable::parse('2018-01-01')))))->toBe([])
        ->and(enrichmentEdgesPassing($filter->cypher($scene['user'], $scene['realm'], 'r', Validity::at(CarbonImmutable::parse('2022-01-01')))))->toBe([$film]);
});

it('hides an enrichment edge once the only user fact about the film is closed', function () {
    $scene = roleMatrixScene(RealmRole::RealmAdmin, false);
    $note = $scene['notes']['own shared'];
    $film = enrichedFilmFact($note, CarbonImmutable::parse('2020-01-01'), CarbonImmutable::parse('2021-01-01'));
    enrichFilm($note->realm_id, $film, $note->author_id, NoteVisibility::Shared, CarbonImmutable::parse('2020-06-01'));
    app(Neo4jConnection::class)->client()->run('MATCH ({id: $film})-[m:MENTIONED_IN]-() DELETE m', ['film' => $film]);

    expect(enrichmentEdgesPassing(app(PermissionFilter::class)->cypher($scene['user'], $scene['realm'], 'r')))->toBe([]);
});

it('never shows an existing node through an enrichment edge alone when the user sees none of its own edges', function () {
    $scene = roleMatrixScene(RealmRole::ReaderAll, false);
    $shared = $scene['notes']['others shared'];
    $private = $scene['notes']['others private'];
    $film = enrichedFilmFact($shared);
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $private->realm_id,
        provenance: new Provenance(authorId: $private->author_id, visibility: $private->visibility, sourceNoteId: $private->id),
        nodes: [
            new NodeWrite('Work', "private-work-{$private->id}", ['title' => 'Private work']),
            new NodeWrite('Genre', "genre-{$film}", ['name' => 'Genre from a private note']),
        ],
        edges: [new EdgeWrite('HAS_GENRE', "private-work-{$private->id}", "genre-{$film}")],
    ));
    enrichFilm($shared->realm_id, $film, $shared->author_id, NoteVisibility::Shared);
    $filter = app(PermissionFilter::class);

    expect(enrichmentEdgesPassing($filter->cypher($scene['user'], $scene['realm'], 'r')))->toBe([$film])
        ->and(visibleGenres($filter->visibleNode($scene['user'], $scene['realm'], 'n')))->toBe(0);
});
