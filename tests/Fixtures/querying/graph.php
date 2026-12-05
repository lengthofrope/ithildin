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
use App\Querying\ToolResult;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;

/**
 * Write facts sourced from a note through the one graph write path: nodes as id => [label, name], edges as [type, from id, to id].
 *
 * @param array<string, array{0: string, 1: string}> $nodes
 * @param list<array{0: string, 1: string, 2: string}> $edges
 */
function queryingWrite(Note $note, array $nodes, array $edges, string $origin = 'user'): void
{
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $note->realm_id,
        provenance: new Provenance(authorId: $note->author_id, visibility: $note->visibility, sourceNoteId: $note->id, origin: $origin),
        nodes: array_map(
            fn (string $id, array $node) => new NodeWrite($node[0], $id, [$node[0] === 'Work' ? 'title' : 'name' => $node[1]]),
            array_keys($nodes),
            $nodes,
        ),
        edges: array_map(fn (array $edge) => new EdgeWrite(...$edge), $edges),
    ));
}

/**
 * A contributor of a fresh realm with one shared note to write facts from.
 *
 * @return array{user: User, realm: Realm, note: Note}
 */
function queryingContributor(): array
{
    $realm = Realm::factory()->create();
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);

    return ['user' => $user, 'realm' => $realm, 'note' => Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id])];
}

/**
 * Run a raw statement on the graph.
 *
 * @param array<string, mixed> $parameters
 */
function queryingCypher(string $cypher, array $parameters = []): void
{
    app(Neo4jConnection::class)->client()->run($cypher, $parameters);
}

/**
 * Decode a tool payload.
 *
 * @return array<string, mixed>
 */
function queryingPayload(ToolResult $result): array
{
    return json_decode($result->payload, true, flags: JSON_THROW_ON_ERROR);
}
