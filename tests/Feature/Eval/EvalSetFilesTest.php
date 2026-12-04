<?php

use App\Notes\NoteCapture;
use App\Notes\NoteVisibility;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Decode one JSON file of the eval set.
 *
 * @return list<array<string, mixed>>
 */
function evalSetFile(string $path): array
{
    return json_decode(file_get_contents(base_path($path)), true, flags: JSON_THROW_ON_ERROR);
}

it('holds fixture notes with unique fixed UUIDs', function () {
    $ids = array_column(evalSetFile('evals/fixtures/notes.json'), 'id');

    expect($ids)->not->toBeEmpty()
        ->and(array_unique($ids))->toHaveCount(count($ids));

    foreach ($ids as $id) {
        expect(Str::isUuid($id))->toBeTrue("{$id} is not a UUID");
    }
});

it('holds fixture notes that capture would accept', function () {
    foreach (evalSetFile('evals/fixtures/notes.json') as $note) {
        expect($note['author'] ?? null)->toBeString()->not->toBeEmpty()
            ->and(NoteVisibility::tryFrom($note['visibility'] ?? ''))->not->toBeNull("{$note['id']} has an unknown visibility")
            ->and(Carbon::parse($note['created_at'])->isPast())->toBeTrue()
            ->and(trim($note['text'] ?? ''))->not->toBe('')
            ->and(mb_strlen($note['text']))->toBeLessThanOrEqual(NoteCapture::MAX_LENGTH);
    }
});
