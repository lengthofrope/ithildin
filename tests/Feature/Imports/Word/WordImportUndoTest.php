<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\ManualEntry;
use App\Graph\NodeWrite;
use App\Graph\NoteGraphWriter;
use App\Graph\Provenance;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportReviewRefused;
use App\Imports\ImportRowStatus;
use App\Imports\Word\WordImport;
use App\Imports\Word\WordImportUndo;
use App\Extraction\ExtractionStatus;
use App\Models\Extraction;
use App\Models\ImportBatch;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteEmbedder;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use App\Retrieval\NoteHit;
use App\Retrieval\NoteSearch;
use App\Retrieval\RagAnswerer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../../Fixtures/word/docx-fixture.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->admin = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $this->realm, RealmRole::RealmAdmin);
});

/**
 * Import a document with one paragraph per given text as a Word batch, without running the queue.
 *
 * @param list<string> $paragraphs
 */
function undoWordBatch(array $paragraphs, User $user, Realm $realm): ImportBatch
{
    Queue::fake();
    $upload = new UploadedFile(docxFixture(array_map(fn (string $text): array => ['paragraph', $text], $paragraphs)), 'doc.docx', null, null, true);

    return app(WordImport::class)->import($user, $realm, [$upload], NoteVisibility::Shared)->batch;
}

/**
 * Write a note-sourced fact: a new Person parented to an existing node.
 */
function writeNoteFact(Note $note, string $name, string $parentId): string
{
    $id = (string) Illuminate\Support\Str::uuid();
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $note->realm_id,
        provenance: new Provenance(authorId: $note->author_id, visibility: $note->visibility, sourceNoteId: $note->id),
        nodes: [new NodeWrite('Person', $id, ['name' => $name])],
        edges: [new EdgeWrite('PARENT_OF', $parentId, $id)],
    ));

    return $id;
}

/**
 * The names of the Person nodes of the graph, sorted.
 *
 * @return list<string>
 */
function undoPeople(): array
{
    $names = collect(test()->graph()->run('MATCH (p:Person) RETURN p.name AS name'))->map(fn ($row) => $row->get('name'))->all();
    sort($names);

    return $names;
}

it('withdraws the notes of the batch and removes their nodes, edges and orphaned entities but keeps other facts', function () {
    $manual = app(ManualEntry::class)->addPerson($this->admin, $this->realm, 'Anna');
    $annaId = test()->graph()->run('MATCH (p:Person {name: "Anna"}) RETURN p.id AS id')->first()->get('id');
    $batch = undoWordBatch(['Bob is a child of Anna.', 'Unrelated paragraph.'], $this->admin, $this->realm);
    $notes = Note::query()->where('import_batch_id', $batch->id)->orderBy('id')->get();
    $chunks = [['position' => 0, 'start' => 0, 'length' => 4, 'embedding' => [1.0, 0.0]]];
    foreach ($notes as $note) {
        app(NoteGraphWriter::class)->write($note, $chunks, 1);
    }
    writeNoteFact($notes[0], 'Bob', $annaId);
    expect(undoPeople())->toBe(['Anna', 'Bob']);

    app(WordImportUndo::class)->undo($this->admin, $batch);

    expect(Note::query()->where('import_batch_id', $batch->id)->whereNull('withdrawn_at')->count())->toBe(0)
        ->and(Note::count())->toBe(3)
        ->and(undoPeople())->toBe(['Anna'])
        ->and($this->graph()->run('MATCH (n:Note) RETURN n.id AS id')->count())->toBe(1)
        ->and(collect($this->graph()->run('MATCH (k:NoteChunk) RETURN k.id AS id, k.note_id AS n'))->map(fn ($r) => $r->get('n'))->all())->toBe([$manual->note_id])
        ->and($batch->fresh()->status)->toBe(ImportBatchStatus::Undone)
        ->and($batch->rows()->pluck('status')->unique()->all())->toBe([ImportRowStatus::Undone])
        ->and($manual->note->fresh()->withdrawn_at)->toBeNull();
});

it('supersedes the open extractions of the withdrawn notes and leaves finished ones', function () {
    $batch = undoWordBatch(['One paragraph.'], $this->admin, $this->realm);
    $note = Note::query()->where('import_batch_id', $batch->id)->sole();
    $open = Extraction::create(['note_id' => $note->id, 'realm_id' => $this->realm->id, 'status' => ExtractionStatus::Proposed]);
    $reviewed = Extraction::create(['note_id' => $note->id, 'realm_id' => $this->realm->id, 'status' => ExtractionStatus::Reviewed]);

    app(WordImportUndo::class)->undo($this->admin, $batch);

    expect($open->fresh()->status)->toBe(ExtractionStatus::Superseded)
        ->and($reviewed->fresh()->status)->toBe(ExtractionStatus::Reviewed);
});

it('lets the same documents be imported again after an undo', function () {
    $batch = undoWordBatch(['One paragraph.'], $this->admin, $this->realm);
    app(WordImportUndo::class)->undo($this->admin, $batch);

    $again = undoWordBatch(['One paragraph.'], $this->admin, $this->realm);

    expect($again->rows)->toHaveCount(1)
        ->and(Note::query()->whereNull('withdrawn_at')->count())->toBe(1);
});

it('refuses users who may not manage the realm, undone batches and structured batches', function () {
    $batch = undoWordBatch(['One paragraph.'], $this->admin, $this->realm);
    $writer = User::factory()->create();
    app(MembershipManager::class)->add($writer, $this->realm, RealmRole::Contributor);

    expect(fn () => app(WordImportUndo::class)->undo($writer, $batch))->toThrow(AuthorizationException::class);

    app(WordImportUndo::class)->undo($this->admin, $batch);
    expect(fn () => app(WordImportUndo::class)->undo($this->admin, $batch->fresh()))->toThrow(ImportReviewRefused::class);

    $structured = ImportBatch::factory()->create(['realm_id' => $this->realm->id, 'status' => ImportBatchStatus::Done]);
    expect(fn () => app(WordImportUndo::class)->undo($this->admin, $structured))->toThrow(ImportReviewRefused::class);
});

it('gives no search hits and no citations for withdrawn notes to any role', function (?RealmRole $role, bool $globalAdmin) {
    config()->set('ithildin.retrieval', ['top_k' => 10, 'min_similarity' => 0.2]);
    $scene = roleMatrixScene($role, $globalAdmin);
    $scene['user']->forceFill(['active_realm_id' => $scene['realm']->id])->save();
    Note::query()->update(['text' => 'Anna lives in Utrecht']);
    foreach ($scene['notes'] as $note) {
        app(NoteEmbedder::class)->embed($note->refresh());
    }
    $batch = ImportBatch::factory()->create(['realm_id' => $scene['realm']->id, 'kind' => 'word', 'status' => ImportBatchStatus::Done]);
    Note::query()->where('realm_id', $scene['realm']->id)->update(['import_batch_id' => $batch->id]);
    $admin = User::factory()->create(['is_global_admin' => true]);

    app(WordImportUndo::class)->undo($admin, $batch);

    $hits = app(NoteSearch::class)->search($scene['user'], $scene['realm'], 'Anna lives in Utrecht');
    $this->fakeModels()->replyWith(json_encode([
        'answer' => 'Utrecht',
        'cited_note_ids' => array_map(fn (Note $note): string => $note->id, array_values($scene['notes'])),
    ]));
    $answer = app(RagAnswerer::class)->ask($scene['user'], $scene['realm'], 'Anna lives in Utrecht');
    $sceneIds = array_map(fn (Note $note): string => $note->id, array_values($scene['notes']));
    $inRealm = array_diff($sceneIds, [$scene['notes']['other realm']->id]);

    expect(array_intersect(array_map(fn (NoteHit $hit): string => $hit->noteId, $hits), $inRealm))->toBe([])
        ->and(array_intersect($answer->citedNoteIds, $inRealm))->toBe([]);
})->with('role matrix');
