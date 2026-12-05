<?php

use App\Eval\EvalFixtureLoader;
use App\Eval\QuestionType;
use App\Graph\Ontology;
use App\Notes\NoteVisibility;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Decode one JSON file of the extraction eval set.
 *
 * @return array<int|string, mixed>
 */
function extractionSetFile(string $path): array
{
    return json_decode(file_get_contents(base_path($path)), true, flags: JSON_THROW_ON_ERROR);
}

it('holds extraction fixture notes with unique UUIDs that are not in the main fixture', function () {
    $ids = array_column(extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES), 'id');
    $main = array_column(extractionSetFile(EvalFixtureLoader::DEFAULT_PATH), 'id');

    expect($ids)->not->toBeEmpty()
        ->and(array_unique($ids))->toHaveCount(count($ids))
        ->and(array_intersect($ids, $main))->toBe([]);

    foreach (extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES) as $note) {
        expect(Str::isUuid($note['id']))->toBeTrue()
            ->and($note['author'])->toBe(EvalFixtureLoader::OWNER_KEY)
            ->and(NoteVisibility::tryFrom($note['visibility']))->not->toBeNull()
            ->and(Carbon::parse($note['created_at'])->isPast())->toBeTrue()
            ->and(trim($note['text']))->not->toBe('');
    }
});

it('holds fuzzy recall and temporal questions that expect extraction fixture notes and ontology facts', function () {
    $questions = extractionSetFile(EvalFixtureLoader::EXTRACTION_QUESTIONS);
    $noteIds = array_column(extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES), 'id');
    $mainQuestionIds = array_column(extractionSetFile('evals/questions.json'), 'id');
    $ontology = app(Ontology::class);

    expect(array_values(array_unique(array_column($questions, 'type'))))->toEqualCanonicalizing([QuestionType::FuzzyRecall->value, QuestionType::Temporal->value])
        ->and(array_intersect(array_column($questions, 'id'), $mainQuestionIds))->toBe([]);

    foreach ($questions as $question) {
        expect(trim($question['question']))->not->toBe('')
            ->and(trim($question['expected_answer']))->not->toBe('')
            ->and($question['expected_note_ids'])->not->toBeEmpty()
            ->and(array_diff($question['expected_note_ids'], $noteIds))->toBe([])
            ->and($question['expected_facts'])->not->toBeEmpty();

        foreach ($question['expected_facts'] as $fact) {
            $ontology->assertRelationship($fact['type'], $fact['subject']['label'], $fact['object']['label']);
        }
    }
});

it('scripts one valid reply for every extraction fixture note', function () {
    $replies = extractionSetFile('tests/Fixtures/eval/extraction-responses.json');

    expect(array_keys($replies))->toEqualCanonicalizing(array_column(extractionSetFile(EvalFixtureLoader::EXTRACTION_NOTES), 'id'));
});
