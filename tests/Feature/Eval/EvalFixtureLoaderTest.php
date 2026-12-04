<?php

use App\Eval\EvalFixtureLoader;
use App\Models\Note;
use App\Models\User;
use App\Notes\NoteOrigin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

/**
 * Decode the fixture notes the loader reads.
 *
 * @return list<array<string, mixed>>
 */
function fixtureNotes(): array
{
    return json_decode(file_get_contents(base_path(EvalFixtureLoader::DEFAULT_PATH)), true, flags: JSON_THROW_ON_ERROR);
}

it('creates the Eval realm and inserts every fixture note as written by the owner', function () {
    $owner = User::factory()->globalAdmin()->create();

    $realm = app(EvalFixtureLoader::class)->load($owner);

    expect($realm->name)->toBe(EvalFixtureLoader::REALM_NAME)
        ->and(Note::where('realm_id', $realm->id)->count())->toBe(count(fixtureNotes()));

    foreach (fixtureNotes() as $fixture) {
        $note = Note::findOrFail($fixture['id']);

        expect($note->realm_id)->toBe($realm->id)
            ->and($note->author_id)->toBe($owner->id)
            ->and($note->text)->toBe($fixture['text'])
            ->and($note->visibility->value)->toBe($fixture['visibility'])
            ->and($note->origin)->toBe(NoteOrigin::Capture)
            ->and($note->created_at->equalTo(Carbon::parse($fixture['created_at'])))->toBeTrue("{$fixture['id']} lost its created_at");
    }
});
