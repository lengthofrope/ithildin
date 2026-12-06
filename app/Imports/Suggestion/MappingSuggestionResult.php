<?php

namespace App\Imports\Suggestion;

/**
 * The outcome of one mapping suggestion: the suggestion to store on the batch, or the reason none could be made.
 */
final readonly class MappingSuggestionResult
{
    /**
     * @param array<string, mixed>|null $suggestion the stored suggestion shape of SuggestionToMapping, null on failure
     * @param string|null $failure why no suggestion could be made, null on success
     */
    private function __construct(
        public ?array $suggestion,
        public ?string $failure,
    ) {
    }

    /**
     * A result holding the suggestion.
     *
     * @param array<string, mixed> $suggestion
     */
    public static function suggested(array $suggestion): self
    {
        return new self($suggestion, null);
    }

    /**
     * A result holding the reason no suggestion could be made.
     */
    public static function failed(string $reason): self
    {
        return new self(null, $reason);
    }
}
