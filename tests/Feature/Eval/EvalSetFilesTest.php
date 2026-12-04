<?php

use App\Eval\QuestionType;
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

it('holds 30 questions with unique ids, a question and an expected answer', function () {
    $questions = evalSetFile('evals/questions.json');
    $ids = array_column($questions, 'id');

    expect($questions)->toHaveCount(30)
        ->and(array_unique($ids))->toHaveCount(30);

    foreach ($questions as $question) {
        expect(trim($question['question'] ?? ''))->not->toBe('', "{$question['id']} has no question")
            ->and(trim($question['expected_answer'] ?? ''))->not->toBe('', "{$question['id']} has no expected answer");
    }
});

it('covers all eight question types at least twice and no other type', function () {
    $counts = array_count_values(array_column(evalSetFile('evals/questions.json'), 'type'));

    expect(array_keys($counts))->toEqualCanonicalizing(array_column(QuestionType::cases(), 'value'))
        ->and(QuestionType::cases())->toHaveCount(8)
        ->and(min($counts))->toBeGreaterThanOrEqual(2);
});

it('expects fixture notes for every question except discovery', function () {
    $fixtureIds = array_column(evalSetFile('evals/fixtures/notes.json'), 'id');

    foreach (evalSetFile('evals/questions.json') as $question) {
        $expected = $question['expected_note_ids'];

        expect($expected)->toBeArray()
            ->and(array_unique($expected))->toHaveCount(count($expected))
            ->and(array_diff($expected, $fixtureIds))->toBe([], "{$question['id']} references an unknown fixture note");

        if ($question['type'] !== QuestionType::Discovery->value) {
            expect($expected)->not->toBeEmpty("{$question['id']} expects no fixture notes");
        }
    }
});
