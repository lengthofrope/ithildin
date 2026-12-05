<?php

namespace App\Extraction;

/**
 * What the parser made of a valid extraction response: the items to store, what it dropped and why, and the new types to propose.
 */
final readonly class ParsedExtraction
{
    /**
     * @param list<array{kind: string, key: string, proposal: array<string, mixed>, suggested_match: array{id: string, label: string, name: string}|null, confidence: float|null, status: ExtractionItemStatus}> $items
     * @param list<array{kind: string, key: string, reason: string, item: mixed}> $dropped
     * @param list<array{kind: string, name: string, description: string}> $newTypes
     */
    public function __construct(
        public array $items,
        public array $dropped,
        public array $newTypes,
    ) {
    }
}
