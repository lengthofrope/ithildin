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
use App\Realms\MembershipManager;
use App\Realms\RealmRole;

/**
 * Write taste facts from a note through the one graph write path: each edge as [type, person id, item id], where a person id
 * names a Person and an item id starting with `series-` a Work (any other item is a Genre).
 *
 * @param list<array{0: string, 1: string, 2: string}> $edges
 */
function discoveryTaste(Note $note, array $edges): void
{
    $nodes = collect($edges)->flatMap(fn (array $edge) => [$edge[1], $edge[2]])->unique()->values()
        ->map(fn (string $id) => match (true) {
            str_starts_with($id, 'series-') => new NodeWrite('Work', $id, ['title' => ucfirst(str_replace('-', ' ', $id)), 'kind' => 'series']),
            str_starts_with($id, 'genre-') => new NodeWrite('Genre', $id, ['name' => ucfirst(str_replace('-', ' ', $id))]),
            default => new NodeWrite('Person', $id, ['name' => ucfirst($id)]),
        })->all();

    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $note->realm_id,
        provenance: new Provenance(authorId: $note->author_id, visibility: $note->visibility, sourceNoteId: $note->id),
        nodes: $nodes,
        edges: array_map(fn (array $edge) => new EdgeWrite(...$edge), $edges),
    ));
}

/**
 * The taste edges of `liker` towards each of the items, as edge rows for {@see discoveryTaste()}.
 *
 * @param list<string> $items
 * @return list<array{0: string, 1: string, 2: string}>
 */
function discoveryLikes(string $liker, array $items, string $type = 'LIKES'): array
{
    return array_map(fn (string $item) => [$type, $liker, $item], $items);
}

/**
 * A realm with a shared note by a contributor, ready to hold the Alex and Sam scene.
 *
 * @return array{realm: Realm, author: User, note: Note}
 */
function discoveryRealm(): array
{
    $realm = Realm::factory()->create();
    $author = User::factory()->create();
    app(MembershipManager::class)->add($author, $realm, RealmRole::Contributor);

    return ['realm' => $realm, 'author' => $author, 'note' => Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id])];
}

/**
 * The Alex and Sam scene: both like series 1 to 3 and Alex also likes series 4, all from the given note; a prefix keeps
 * node ids apart when a second realm holds the scene too.
 */
function discoveryAlexAndSam(Note $note, string $prefix = ''): void
{
    $series = array_map(fn (int $n) => "series-{$prefix}{$n}", [1, 2, 3, 4]);

    discoveryTaste($note, [
        ...discoveryLikes("{$prefix}alex", $series),
        ...discoveryLikes("{$prefix}sam", array_slice($series, 0, 3)),
    ]);
}

/**
 * The ids of the edges between two nodes, sorted.
 *
 * @return list<string>
 */
function discoveryEdgeIds(string $fromId, string $toId): array
{
    $rows = app(Neo4jConnection::class)->client()->run(
        'MATCH ({id: $from})-[r]->({id: $to}) RETURN r.id AS id ORDER BY id',
        ['from' => $fromId, 'to' => $toId],
    );

    return collect($rows)->map(fn ($row) => $row->get('id'))->all();
}

/**
 * Run a raw statement on the graph.
 *
 * @param array<string, mixed> $parameters
 */
function discoveryCypher(string $cypher, array $parameters = []): void
{
    app(Neo4jConnection::class)->client()->run($cypher, $parameters);
}
