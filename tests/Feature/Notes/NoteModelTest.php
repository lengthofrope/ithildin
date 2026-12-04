<?php

use App\Models\Note;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('creates a note with a uuid and enum casts', function () {
    $note = Note::factory()->create(['visibility' => NoteVisibility::Private]);

    $fresh = Note::findOrFail($note->id);

    expect($fresh->id)->toBeString()->toHaveLength(36)
        ->and($fresh->visibility)->toBe(NoteVisibility::Private)
        ->and($fresh->origin)->toBe(NoteOrigin::Capture)
        ->and($fresh->created_at)->not->toBeNull();
});

it('throws when saving an existing note', function () {
    $note = Note::factory()->create();
    $note->text = 'changed';

    expect(fn () => $note->save())->toThrow(LogicException::class);
    expect(Note::findOrFail($note->id)->text)->not->toBe('changed');
});

it('throws when deleting a note', function () {
    $note = Note::factory()->create();

    expect(fn () => $note->delete())->toThrow(LogicException::class);
    expect(Note::count())->toBe(1);
});

it('has a realm_id foreign key and a unique author and client id', function () {
    expect(app(App\Realms\RealmColumnAudit::class)->violations())->toBe([]);

    $note = Note::factory()->create(['client_id' => 'abc']);

    expect(fn () => Note::factory()->create(['author_id' => $note->author_id, 'client_id' => 'abc']))
        ->toThrow(Illuminate\Database\QueryException::class);
});
