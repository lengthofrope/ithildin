<?php

namespace App\Permissions;

/**
 * A parenthesised Cypher WHERE fragment with the parameters it binds, ready to be joined into a larger query with AND.
 */
final readonly class CypherCondition
{
    /**
     * @param string $where The condition, wrapped in parentheses.
     * @param array<string, mixed> $parameters The parameters the condition refers to, keyed by name without the `$`.
     */
    public function __construct(
        public string $where,
        public array $parameters,
    ) {
    }
}
