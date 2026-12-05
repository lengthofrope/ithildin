<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\Neo4jConnection;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Note;
use App\Permissions\PermissionFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Write a `Person LIKES Artist` fact sourced from each note, with node ids derived from the note id.
 */
function writeLikesFor(Note ...$notes): void
{
    foreach ($notes as $note) {
        app(GraphWriter::class)->write(new GraphWrite(
            realmId: $note->realm_id,
            provenance: new Provenance(authorId: $note->author_id, visibility: $note->visibility, sourceNoteId: $note->id),
            nodes: [
                new NodeWrite('Person', "person-{$note->id}", ['name' => "Person of {$note->id}"]),
                new NodeWrite('Artist', "artist-{$note->id}", ['name' => "Artist of {$note->id}"]),
            ],
            edges: [new EdgeWrite('LIKES', "person-{$note->id}", "artist-{$note->id}")],
        ));
    }
}

/**
 * Run a read query on the test graph and return one column, sorted.
 *
 * @param array<string, mixed> $parameters
 * @return list<mixed>
 */
function graphColumn(string $cypher, array $parameters, string $column): array
{
    $rows = app(Neo4jConnection::class)->client()->run($cypher, $parameters);

    return collect($rows)->map(fn ($row) => $row->get($column))->sort()->values()->all();
}

it('lets exactly the edges through whose source note the role may see', function (?\App\Realms\RealmRole $role, bool $globalAdmin, array $expected) {
    $scene = roleMatrixScene($role, $globalAdmin);
    writeLikesFor(...array_values($scene['notes']));
    $condition = app(PermissionFilter::class)->cypher($scene['user'], $scene['realm'], 'r');

    $sources = graphColumn(
        "MATCH ()-[r:LIKES]->() WHERE {$condition->where} RETURN r.source_note_id AS id",
        $condition->parameters,
        'id',
    );

    expect(roleMatrixKinds($scene['notes'], $sources))->toBe(collect($expected)->sort()->values()->all());
})->with('role matrix');
