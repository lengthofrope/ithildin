<?php

use App\Models\Note;
use App\Notes\NoteEmbedder;
use App\Retrieval\NoteHit;
use App\Retrieval\NoteSearch;
use App\Retrieval\RagAnswerer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    config()->set('ithildin.retrieval', ['top_k' => 10, 'min_similarity' => 0.2]);
});

/**
 * The role matrix scene with the caller's active realm set, every note carrying the same text and embedded.
 *
 * @return array{user: App\Models\User, realm: App\Models\Realm, notes: array<string, Note>}
 */
function embeddedRoleScene(?App\Realms\RealmRole $role, bool $globalAdmin): array
{
    $scene = roleMatrixScene($role, $globalAdmin);
    $scene['user']->forceFill(['active_realm_id' => $scene['realm']->id])->save();
    Note::query()->update(['text' => 'Anna lives in Utrecht']);
    foreach ($scene['notes'] as $note) {
        app(NoteEmbedder::class)->embed($note->refresh());
    }

    return $scene;
}

it('lists exactly the notes the role may see', function (?App\Realms\RealmRole $role, bool $globalAdmin, array $visible) {
    $scene = roleMatrixScene($role, $globalAdmin);
    $scene['user']->forceFill(['active_realm_id' => $scene['realm']->id])->save();

    $response = $this->actingAs($scene['user']->refresh())->get('/notes')->assertOk();

    foreach (['own shared', 'own private', 'others shared', 'others private'] as $kind) {
        $url = '/notes/'.$scene['notes'][$kind]->id;
        in_array($kind, $visible, true) ? $response->assertSee($url, false) : $response->assertDontSee($url, false);
    }
})->with('role matrix');

it('shows the note page of visible notes and answers 404 for hidden and other-realm notes', function (?App\Realms\RealmRole $role, bool $globalAdmin, array $visible) {
    $scene = roleMatrixScene($role, $globalAdmin);
    $scene['user']->forceFill(['active_realm_id' => $scene['realm']->id])->save();
    $hasAccess = $role !== null || $globalAdmin;

    foreach ($scene['notes'] as $kind => $note) {
        if ($kind === 'other realm' && ! $hasAccess) {
            continue;
        }

        $response = $this->actingAs($scene['user']->refresh())->get('/notes/'.$note->id);
        in_array($kind, $visible, true) ? $response->assertOk() : $response->assertNotFound();
    }
})->with('role matrix');

it('searches exactly the notes the role may see', function (?App\Realms\RealmRole $role, bool $globalAdmin, array $visible) {
    $scene = embeddedRoleScene($role, $globalAdmin);

    $hits = app(NoteSearch::class)->search($scene['user'], $scene['realm'], 'Anna lives in Utrecht');

    expect(roleMatrixKinds($scene['notes'], array_map(fn (NoteHit $hit): string => $hit->noteId, $hits)))
        ->toBe(collect($visible)->sort()->values()->all());
})->with('role matrix');

it('sends and cites exactly the notes the role may see in an answer', function (?App\Realms\RealmRole $role, bool $globalAdmin, array $visible) {
    $scene = embeddedRoleScene($role, $globalAdmin);
    $this->fakeModels()->replyWith(json_encode([
        'answer' => 'Utrecht',
        'cited_note_ids' => array_map(fn (Note $note): string => $note->id, array_values($scene['notes'])),
    ]));

    $answer = app(RagAnswerer::class)->ask($scene['user'], $scene['realm'], 'Anna lives in Utrecht');

    expect(roleMatrixKinds($scene['notes'], $answer->citedNoteIds))->toBe(collect($visible)->sort()->values()->all());

    $prompt = collect($this->fakeModels()->chatRequests())->flatMap(fn (array $request) => array_column($request['messages'], 'content'))->implode("\n");
    foreach ($scene['notes'] as $kind => $note) {
        in_array($kind, $visible, true) ? expect($prompt)->toContain($note->id) : expect($prompt)->not->toContain($note->id);
    }
})->with('role matrix');
