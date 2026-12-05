<?php

namespace App\Extraction;

use InvalidArgumentException;

/**
 * Finds the relational terms of `ithildin.resolution.relations` ("my sister", a bare "dad") in a note and says which family edge of the author's person each one follows.
 */
class RelationalTerms
{
    private const DIRECTIONS = ['in', 'out', 'both'];

    private const POSSESSIVES_AND_DETERMINERS = ['her', 'his', 'their', 'our', 'your', 'its', 'a', 'an', 'the', 'this', 'that'];

    /**
     * The relational terms in the text in order of first appearance, once per term, each with the phrase as written in lower case ("my " included when it precedes the term), the relationship type and the direction seen from the author's person.
     *
     * @return list<array{phrase: string, type: string, direction: string}>
     *
     * @throws InvalidArgumentException when a configured relation has an unknown direction or an unusable type
     */
    public function in(string $text): array
    {
        $relations = (array) config('ithildin.resolution.relations', []);

        if ($relations === []) {
            return [];
        }

        $terms = implode('|', array_map(fn (string $term): string => preg_quote($term, '/'), array_keys($relations)));
        preg_match_all("/(?<![\\p{L}\\p{N}])((?:my\\s+)?)({$terms})(?![\\p{L}\\p{N}])/iu", $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $found = [];

        foreach ($matches as $match) {
            $term = mb_strtolower($match[2][0]);

            if (isset($found[$term])) {
                continue;
            }

            $relation = $relations[$term];
            $this->assertRelation($term, $relation);

            if ($match[1][0] === '' && ! $this->countsBare($relation, substr($text, 0, $match[0][1]))) {
                continue;
            }

            $found[$term] = [
                'phrase' => mb_strtolower(preg_replace('/\s+/u', ' ', $match[1][0].$match[2][0])),
                'type' => $relation['type'],
                'direction' => $relation['direction'],
            ];
        }

        return array_values($found);
    }

    /**
     * Whether a term without "my" counts: only when its relation may stand bare and the word right before it is not a possessive, a determiner or a word ending in 's ("his dad", "the son", "Lisa's dad").
     *
     * @param array{bare?: bool} $relation
     */
    private function countsBare(array $relation, string $before): bool
    {
        if (($relation['bare'] ?? false) !== true) {
            return false;
        }

        if (preg_match("/([\\p{L}\\p{N}'’]+)\\s+$/u", $before, $word) !== 1) {
            return true;
        }

        $word = mb_strtolower($word[1]);

        return ! in_array($word, self::POSSESSIVES_AND_DETERMINERS, true)
            && preg_match("/['’]s$/u", $word) !== 1;
    }

    /**
     * Refuse a configured relation whose type is not an UPPER_SNAKE_CASE name or whose direction is unknown, since both end up in query text.
     *
     * @param mixed $relation
     */
    private function assertRelation(string $term, mixed $relation): void
    {
        $valid = is_array($relation)
            && is_string($relation['type'] ?? null) && preg_match('/^[A-Z][A-Z0-9_]*$/', $relation['type']) === 1
            && in_array($relation['direction'] ?? null, self::DIRECTIONS, true);

        if (! $valid) {
            throw new InvalidArgumentException("The relational term [{$term}] needs a relationship type and a direction (in, out or both).");
        }
    }
}
