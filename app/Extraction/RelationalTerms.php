<?php

namespace App\Extraction;

use InvalidArgumentException;

/**
 * Finds the relational terms of `ithildin.resolution.relations` ("my sister", "dad") in a note and says which family edge of the author's person each one follows.
 */
class RelationalTerms
{
    private const DIRECTIONS = ['in', 'out', 'both'];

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
        preg_match_all("/(?<![\\p{L}\\p{N}])((?:my\\s+)?)({$terms})(?![\\p{L}\\p{N}])/iu", $text, $matches, PREG_SET_ORDER);
        $found = [];

        foreach ($matches as $match) {
            $term = mb_strtolower($match[2]);

            if (isset($found[$term])) {
                continue;
            }

            $relation = $relations[$term];
            $this->assertRelation($term, $relation);
            $found[$term] = [
                'phrase' => mb_strtolower(preg_replace('/\s+/u', ' ', $match[1].$match[2])),
                'type' => $relation['type'],
                'direction' => $relation['direction'],
            ];
        }

        return array_values($found);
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
