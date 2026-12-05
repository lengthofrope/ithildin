<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\Neo4jConnection;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Note;
use App\Models\User;
use App\Permissions\CypherCondition;
use App\Permissions\PermissionFilter;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Write a `Person LIKES Artist` fact sourced from each note and hide every LIKES edge for the given user.
 */
function writeHiddenLikes(int $hiddenFor, Note ...$notes): void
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

    app(Neo4jConnection::class)->client()->run('MATCH ()-[r:LIKES]->() SET r.hidden_for = $user', ['user' => $hiddenFor]);
}

/**
 * The source notes of the LIKES edges that pass the condition, sorted.
 *
 * @return list<string>
 */
function hiddenLikesPassing(CypherCondition $condition): array
{
    $rows = app(Neo4jConnection::class)->client()->run(
        "MATCH ()-[r:LIKES]->() WHERE {$condition->where} RETURN r.source_note_id AS id",
        $condition->parameters,
    );

    return collect($rows)->map(fn ($row) => $row->get('id'))->sort()->values()->all();
}

/**
 * Whether the role sees edges hidden for someone else: realm admins and global admins do.
 */
function seesHiddenForOthers(?RealmRole $role, bool $globalAdmin): bool
{
    return $globalAdmin || $role === RealmRole::RealmAdmin;
}

it('shows edges hidden for the caller as if they were not hidden', function (?RealmRole $role, bool $globalAdmin, array $expected) {
    $scene = roleMatrixScene($role, $globalAdmin);
    writeHiddenLikes($scene['user']->id, ...array_values($scene['notes']));

    $sources = hiddenLikesPassing(app(PermissionFilter::class)->cypher($scene['user'], $scene['realm'], 'r'));

    expect(roleMatrixKinds($scene['notes'], $sources))->toBe(collect($expected)->sort()->values()->all());
})->with('role matrix');

it('shows edges hidden for someone else only to realm and global admins', function (?RealmRole $role, bool $globalAdmin, array $expected) {
    $scene = roleMatrixScene($role, $globalAdmin);
    writeHiddenLikes(User::factory()->create()->id, ...array_values($scene['notes']));

    $sources = hiddenLikesPassing(app(PermissionFilter::class)->cypher($scene['user'], $scene['realm'], 'r'));

    expect(roleMatrixKinds($scene['notes'], $sources))
        ->toBe(seesHiddenForOthers($role, $globalAdmin) ? collect($expected)->sort()->values()->all() : []);
})->with('role matrix');

it('hides a node reached only through an edge hidden for someone else from other members', function () {
    $scene = roleMatrixScene(RealmRole::ReaderAll, false);
    $note = $scene['notes']['others shared'];
    writeHiddenLikes(User::factory()->create()->id, $note);
    app(Neo4jConnection::class)->client()->run('MATCH ()-[m:MENTIONED_IN]->() DELETE m');
    $condition = app(PermissionFilter::class)->visibleNode($scene['user'], $scene['realm'], 'n');

    $rows = app(Neo4jConnection::class)->client()->run(
        "MATCH (n:Artist) WHERE {$condition->where} RETURN count(n) AS total",
        $condition->parameters,
    );

    expect($rows->first()->get('total'))->toBe(0);
});
