<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\Neo4jConnection;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use Carbon\CarbonImmutable;

/**
 * The nodes and facts of a cluster fixture file in tests/Fixtures/discovery/clusters.
 *
 * @return array{nodes: list<array<string, string>>, facts: list<array{0: string, 1: string, 2: string}>}
 */
function clusterFixture(string $name): array
{
    return json_decode(file_get_contents(__DIR__."/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Write every fact of the fixture into the realm, each from its own shared note by the author, and return the notes keyed by "person TYPE item".
 *
 * @param array{nodes: list<array<string, string>>, facts: list<array{0: string, 1: string, 2: string}>} $fixture
 * @return array<string, Note>
 */
function writeClusterFixture(array $fixture, Realm $realm, User $author): array
{
    $notes = [];

    foreach ($fixture['facts'] as [$person, $type, $item]) {
        $notes["{$person} {$type} {$item}"] = writeClusterFact($fixture, $realm, $author, $person, $type, $item);
    }

    return $notes;
}

/**
 * Write one fact of the fixture from a new note by the author with the given visibility and validity, and return the note.
 *
 * @param array{nodes: list<array<string, string>>, facts: list<array{0: string, 1: string, 2: string}>} $fixture
 */
function writeClusterFact(array $fixture, Realm $realm, User $author, string $person, string $type, string $item, NoteVisibility $visibility = NoteVisibility::Shared, ?CarbonImmutable $validFrom = null, ?CarbonImmutable $validTo = null): Note
{
    $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id, 'visibility' => $visibility]);
    $nodes = collect($fixture['nodes'])->keyBy('id');

    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $realm->id,
        provenance: new Provenance(authorId: $author->id, visibility: $visibility, sourceNoteId: $note->id, validFrom: $validFrom, validTo: $validTo),
        nodes: collect([$person, $item])->map(function (string $id) use ($nodes) {
            $node = $nodes[$id];

            return new NodeWrite($node['label'], $id, collect($node)->except(['label', 'id'])->all());
        })->all(),
        edges: [new EdgeWrite($type, $person, $item)],
    ));

    return $note;
}

/**
 * Hide the graph facts of a note the way a withdrawal does for the permission filter.
 */
function withdrawClusterNote(Note $note): void
{
    app(Neo4jConnection::class)->client()->run(
        'MATCH ()-[r {source_note_id: $id}]-() SET r.withdrawn_at = $at',
        ['id' => $note->id, 'at' => now()->toIso8601String()],
    );
}

/**
 * The fixture with every node id prefixed, so the same scene can be written into a second realm (node ids are unique across realms).
 *
 * @param array{nodes: list<array<string, string>>, facts: list<array{0: string, 1: string, 2: string}>} $fixture
 * @return array{nodes: list<array<string, string>>, facts: list<array{0: string, 1: string, 2: string}>}
 */
function prefixedClusterFixture(array $fixture, string $prefix): array
{
    return [
        'nodes' => array_map(fn (array $node) => [...$node, 'id' => $prefix.$node['id']], $fixture['nodes']),
        'facts' => array_map(fn (array $fact) => [$prefix.$fact[0], $fact[1], $prefix.$fact[2]], $fixture['facts']),
    ];
}
