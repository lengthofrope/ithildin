<?php

namespace App\Eval;

/**
 * The eval questions from the version-controlled questions file.
 */
class EvalQuestions
{
    public const PATH = 'evals/questions.json';

    /**
     * Decode every eval question, in file order.
     *
     * @return list<array{id: string, type: string, question: string, expected_answer: string, expected_note_ids: list<string>}>
     *
     * @throws \JsonException when the questions file is not valid JSON
     */
    public function all(): array
    {
        return json_decode(file_get_contents(base_path(self::PATH)), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * The question with the given id, or null when the file has none.
     *
     * @return array{id: string, type: string, question: string, expected_answer: string, expected_note_ids: list<string>}|null
     */
    public function find(string $id): ?array
    {
        foreach ($this->all() as $question) {
            if ($question['id'] === $id) {
                return $question;
            }
        }

        return null;
    }
}
