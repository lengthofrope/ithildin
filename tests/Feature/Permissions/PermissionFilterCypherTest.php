<?php

use App\Graph\NoteGraphWriter;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Write one chunk per note to the graph so the Cypher condition has chunks to filter.
 */
function writeChunksFor(Note ...$notes): void
{
    foreach ($notes as $note) {
        app(NoteGraphWriter::class)->write($note, [['position' => 0, 'start' => 0, 'length' => 4, 'embedding' => [1.0, 0.0]]], 1);
    }
}

/**
 * The ids of the notes whose chunks pass the permission filter's Cypher condition under the given alias.
 *
 * @return list<string>
 */
function cypherVisibleNoteIds(User $user, Realm $realm, string $alias = 'chunk'): array
{
    $condition = app(PermissionFilter::class)->cypher($user, $realm, $alias);
    $rows = app(\App\Graph\Neo4jConnection::class)->client()->run(
        "MATCH ({$alias}:NoteChunk) WHERE {$condition->where} RETURN DISTINCT {$alias}.note_id AS id",
        $condition->parameters,
    );

    return collect($rows)->map(fn ($row) => $row->get('id'))->sort()->values()->all();
}

/**
 * A realm with a member, another member, shared and private notes of both, and notes in a second realm.
 *
 * @return array{realm: Realm, member: User, other: User}
 */
function permissionScene(): array
{
    $realm = Realm::factory()->create();
    $elsewhere = Realm::factory()->create();
    $member = User::factory()->create();
    $other = User::factory()->create();
    foreach ([$member, $other] as $user) {
        app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);
        app(MembershipManager::class)->add($user, $elsewhere, RealmRole::Contributor);
    }

    writeChunksFor(
        Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $other->id]),
        Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $member->id]),
        Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $other->id]),
        Note::factory()->create(['realm_id' => $elsewhere->id, 'author_id' => $member->id]),
        Note::factory()->private()->create(['realm_id' => $elsewhere->id, 'author_id' => $member->id]),
    );

    return ['realm' => $realm, 'member' => $member, 'other' => $other];
}

it('lets the same chunks through as the Eloquent rule lets notes through', function (string $who) {
    $scene = permissionScene();
    $user = $who === 'admin' ? User::factory()->globalAdmin()->create() : $scene[$who];

    $eloquent = app(PermissionFilter::class)->notes($user, $scene['realm'])->pluck('id')->sort()->values()->all();

    expect($eloquent)->not->toBe([])
        ->and(cypherVisibleNoteIds($user, $scene['realm']))->toBe($eloquent);
})->with(['member', 'other', 'admin']);

it('matches no chunk for a user who may not be in the realm', function () {
    $scene = permissionScene();

    expect(cypherVisibleNoteIds(User::factory()->create(), $scene['realm']))->toBe([]);
});

it('applies the condition to the alias it is given', function () {
    $scene = permissionScene();

    expect(cypherVisibleNoteIds($scene['member'], $scene['realm'], 'k'))
        ->toBe(cypherVisibleNoteIds($scene['member'], $scene['realm']));
});

it('refuses an alias that is not a plain identifier', function () {
    $scene = permissionScene();

    app(PermissionFilter::class)->cypher($scene['member'], $scene['realm'], 'chunk) OR (true');
})->throws(InvalidArgumentException::class);

it('lets exactly the chunks through that the Eloquent rule lets notes through for every role', function (?RealmRole $role, bool $globalAdmin, array $expected) {
    $realm = Realm::factory()->create();
    $otherRealm = Realm::factory()->create();
    $me = User::factory()->create(['is_global_admin' => $globalAdmin]);
    $other = User::factory()->create();
    if ($role !== null) {
        app(MembershipManager::class)->add($me, $realm, $role);
    }
    app(MembershipManager::class)->add($me, $otherRealm, RealmRole::RealmAdmin);
    $notes = [
        'own shared' => Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $me->id]),
        'own private' => Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $me->id]),
        'others shared' => Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $other->id]),
        'others private' => Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $other->id]),
        'other realm' => Note::factory()->create(['realm_id' => $otherRealm->id, 'author_id' => $me->id]),
    ];
    writeChunksFor(...array_values($notes));
    $kinds = collect($notes)->mapWithKeys(fn (Note $note, string $kind) => [$note->id => $kind]);
    $eloquent = app(PermissionFilter::class)->notes($me, $realm)->pluck('id')->sort()->values()->all();

    $visible = collect(cypherVisibleNoteIds($me, $realm))->map(fn (string $id) => $kinds[$id])->sort()->values()->all();

    expect(cypherVisibleNoteIds($me, $realm))->toBe($eloquent)
        ->and($visible)->toBe(collect($expected)->sort()->values()->all());
})->with('role matrix');
