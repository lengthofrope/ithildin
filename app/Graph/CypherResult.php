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
}
