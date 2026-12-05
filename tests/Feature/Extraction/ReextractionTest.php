<?php

use App\Extraction\ExtractionStatus;
use App\Extraction\ExtractNote;
use App\Models\Extraction;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create();
});

/**
 * A note of the given origin in the given realm, withdrawn when asked.
 */
function reextractNote(Realm $realm, NoteOrigin $origin, bool $withdrawn = false): Note
{
    return Note::factory()->create([
        'realm_id' => $realm->id,
        'author_id' => test()->author->id,
        'origin' => $origin,
        'withdrawn_at' => $withdrawn ? now() : null,
    ]);
}

it('queues a new extraction for every not withdrawn capture and import note of the realm', function () {
    $capture = reextractNote($this->realm, NoteOrigin::Capture);
    $import = reextractNote($this->realm, NoteOrigin::Import);

    $this->artisan('ithildin:reextract', ['realm' => $this->realm->id])->assertSuccessful();

    expect(Extraction::query()->pluck('note_id')->sort()->values()->all())->toBe([$capture->id, $import->id])
        ->and(Extraction::query()->where('status', ExtractionStatus::Queued->value)->count())->toBe(2);
    Queue::assertPushed(ExtractNote::class, 2);
});

it('queues another extraction next to an earlier one of the same note', function () {
    $note = reextractNote($this->realm, NoteOrigin::Capture);
    Extraction::create(['note_id' => $note->id, 'realm_id' => $this->realm->id, 'status' => ExtractionStatus::Reviewed]);

    $this->artisan('ithildin:reextract', ['realm' => $this->realm->id])->assertSuccessful();

    expect(Extraction::query()->where('note_id', $note->id)->count())->toBe(2);
});

it('skips withdrawn and manual notes', function () {
    reextractNote($this->realm, NoteOrigin::Capture, withdrawn: true);
    reextractNote($this->realm, NoteOrigin::Manual);

    $this->artisan('ithildin:reextract', ['realm' => $this->realm->id])->assertSuccessful();

    expect(Extraction::count())->toBe(0);
    Queue::assertNotPushed(ExtractNote::class);
});

it('leaves the notes of other realms alone', function () {
    reextractNote(Realm::factory()->create(), NoteOrigin::Capture);

    $this->artisan('ithildin:reextract', ['realm' => $this->realm->id])->assertSuccessful();

    expect(Extraction::count())->toBe(0);
});

it('refuses a realm that does not exist or is not an id', function (string $realm) {
    $this->artisan('ithildin:reextract', ['realm' => $realm])->assertFailed();

    expect(Extraction::count())->toBe(0);
})->with(['9999', 'abc']);
