<?php

use App\Models\Note;
use App\Models\NoteEmbedding;
use App\Notes\EmbeddingStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('counts a note without an embedding row as pending', function () {
    expect(Note::factory()->create()->embeddingStatus())->toBe(EmbeddingStatus::Pending);
});

it('reports the status of the embedding row', function () {
    $note = Note::factory()->create();
    NoteEmbedding::create(['note_id' => $note->id, 'realm_id' => $note->realm_id, 'status' => EmbeddingStatus::Failed, 'error' => 'boom']);

    expect($note->fresh()->embeddingStatus())->toBe(EmbeddingStatus::Failed)
        ->and($note->fresh()->embedding->error)->toBe('boom');
});

it('leaves the note row untouched when its embedding status changes', function () {
    $note = Note::factory()->create();
    $embedding = NoteEmbedding::create(['note_id' => $note->id, 'realm_id' => $note->realm_id, 'status' => EmbeddingStatus::Pending]);
    $embedding->update(['status' => EmbeddingStatus::Embedded]);

    expect($note->fresh()->embeddingStatus())->toBe(EmbeddingStatus::Embedded);
});
