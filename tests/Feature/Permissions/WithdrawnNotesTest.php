<?php

use App\Graph\Neo4jConnection;
use App\Graph\NoteGraphWriter;
use App\Models\Note;
use App\Permissions\PermissionFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Withdraw one note the way an import undo does, past the immutability of the model.
 */
function withdrawRoleMatrixNote(Note $note): void
{
    Note::query()->whereKey($note->id)->update(['withdrawn_at' => now()]);
}

/**
 * Withdraw every note of a role matrix scene.
 *
 * @param array<string, Note> $notes
 */
function withdrawRoleMatrixNotes(array $notes): void
{
    foreach ($notes as $note) {
        withdrawRoleMatrixNote($note);
    }
}

it('hides withdrawn notes from the Eloquent filter for every role', function (?App\Realms\RealmRole $role, bool $globalAdmin) {
    $scene = roleMatrixScene($role, $globalAdmin);
    withdrawRoleMatrixNotes($scene['notes']);

    expect(app(PermissionFilter::class)->notes($scene['user'], $scene['realm'])->count())->toBe(0);
})->with('role matrix');

it('keeps the visible notes listed while a withdrawn one is hidden', function (?App\Realms\RealmRole $role, bool $globalAdmin, array $visible) {
    $scene = roleMatrixScene($role, $globalAdmin);
    withdrawRoleMatrixNote($scene['notes']['own shared']);

    $ids = app(PermissionFilter::class)->notes($scene['user'], $scene['realm'])->pluck('id')->all();

    expect(roleMatrixKinds($scene['notes'], array_values(array_intersect($ids, array_map(fn (Note $n) => $n->id, $scene['notes'])))))
        ->toBe(collect($visible)->reject(fn (string $kind) => $kind === 'own shared')->sort()->values()->all());
})->with('role matrix');

it('does not list withdrawn notes on the notes page', function (?App\Realms\RealmRole $role, bool $globalAdmin) {
    $scene = roleMatrixScene($role, $globalAdmin);
    $scene['user']->forceFill(['active_realm_id' => $scene['realm']->id])->save();
    withdrawRoleMatrixNotes($scene['notes']);

    $response = $this->actingAs($scene['user']->refresh())->get('/notes');

    foreach ($scene['notes'] as $note) {
        $response->assertDontSee('/notes/'.$note->id, false);
    }
})->with('role matrix');

it('hides graph nodes of withdrawn notes from the Cypher condition for every role', function (?App\Realms\RealmRole $role, bool $globalAdmin, array $visible) {
    $scene = roleMatrixScene($role, $globalAdmin);
    foreach ($scene['notes'] as $note) {
        app(NoteGraphWriter::class)->write($note, [['position' => 0, 'start' => 0, 'length' => 4, 'embedding' => [1.0, 0.0]]], 1);
    }
    $ids = fn () => (function () use ($scene): array {
        $condition = app(PermissionFilter::class)->cypher($scene['user'], $scene['realm'], 'chunk');
        $rows = app(Neo4jConnection::class)->client()->run(
            "MATCH (chunk:NoteChunk) WHERE {$condition->where} RETURN DISTINCT chunk.note_id AS id",
            $condition->parameters,
        );

        return roleMatrixKinds($scene['notes'], collect($rows)->map(fn ($row) => $row->get('id'))->all());
    })();

    expect($ids())->toBe(collect($visible)->sort()->values()->all());

    app(Neo4jConnection::class)->client()->run('MATCH (chunk:NoteChunk) SET chunk.withdrawn_at = $at', ['at' => now()->toIso8601String()]);

    expect($ids())->toBe([]);
})->with('role matrix');
