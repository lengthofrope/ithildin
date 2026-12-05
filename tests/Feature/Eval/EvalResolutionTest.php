<?php

use App\Eval\EvalFixtureLoader;
use App\Eval\EvalGraphFixtures;
use App\Eval\QuestionType;
use Illuminate\Support\Str;

/**
 * Decode one JSON file of the eval set.
 *
 * @return array<int|string, mixed>
 */
function resolutionSetFile(string $path): array
{
    return json_decode(file_get_contents(base_path($path)), true, flags: JSON_THROW_ON_ERROR);
}

describe('the resolution fixtures', function () {
    it('adds notes that say "dad", "my sister" and "I used to live in"', function () {
        $text = implode("\n", array_column(resolutionSetFile(EvalFixtureLoader::EXTRACTION_NOTES), 'text'));

        expect($text)->toContain('Dad')->toContain('my sister')->toContain('I used to live in');
    });

    it('adds a father to the graph fixtures through a PARENT_OF relation', function () {
        $facts = resolutionSetFile(EvalGraphFixtures::DIRECTORY.'/facts.json');
        $relations = array_map(fn (array $fact): array => [$fact['subject']['name'], $fact['type'], $fact['object']['name']], $facts['relations']);

        expect(array_column($facts['people'], 'name'))->toContain('Jan')
            ->and($relations)->toContain(['Jan', 'PARENT_OF', 'Me']);
    });

    it('adds Path and Temporal questions that expect the new notes', function () {
        $questions = resolutionSetFile(EvalFixtureLoader::EXTRACTION_QUESTIONS);
        $noteIds = array_column(resolutionSetFile(EvalFixtureLoader::EXTRACTION_NOTES), 'id');
        $resolution = array_filter($questions, fn (array $question): bool => in_array($question['type'], [QuestionType::Path->value, QuestionType::Temporal->value], true) && Str::startsWith($question['id'], 'x') && (int) substr($question['id'], 1) >= 5);

        expect(array_column($resolution, 'type'))->toContain(QuestionType::Path->value, QuestionType::Temporal->value);

        foreach ($resolution as $question) {
            expect(array_diff($question['expected_note_ids'], $noteIds))->toBe([]);
        }
    });
});
