<?php

namespace App\Graph;

/**
 * The rows of a read-only query, already cut off at the row limit.
 */
final readonly class CypherResult
{
    /**
     * @param list<string> $columns column names in result order
     * @param list<list<mixed>> $rows plain-value rows, one value per column
     * @param bool $truncated whether more rows existed than the limit allowed
     */
    public function __construct(
        public array $columns,
        public array $rows,
        public bool $truncated,
    ) {
    }

    /**
     * Format one value for display: booleans as true/false, null as null,
     * other scalars as they are, lists and maps as JSON.
     *
     * @param mixed $value a plain value from a result row
     */
    public static function formatCell(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
        };
    }
}
