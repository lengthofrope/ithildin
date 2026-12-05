<?php

namespace App\Imports;

/**
 * What a reviewer decided for one proposed item of a batch: pick a candidate or keep both for a conflict, accept or reject a new entity of a check-by-hand label.
 */
final readonly class ImportDecision
{
    public const PICK = 'pick';

    public const KEEP_BOTH = 'keep_both';

    public const ACCEPT = 'accept';

    public const REJECT = 'reject';

    /**
     * @param string $action one of the action constants
     * @param string|null $candidate the picked candidate's node id, only for pick
     */
    private function __construct(
        public string $action,
        public ?string $candidate = null,
    ) {
    }

    /**
     * Link the conflicting item to the candidate with this node id.
     */
    public static function pick(string $candidateId): self
    {
        return new self(self::PICK, $candidateId);
    }

    /**
     * Create the conflicting item as a new node next to its candidates.
     */
    public static function keepBoth(): self
    {
        return new self(self::KEEP_BOTH);
    }

    /**
     * Write the new entity.
     */
    public static function accept(): self
    {
        return new self(self::ACCEPT);
    }

    /**
     * Leave the new entity, and the edges that need it, out of the graph.
     */
    public static function reject(): self
    {
        return new self(self::REJECT);
    }

    /**
     * Rebuild a decision from its stored form.
     *
     * @param array{action: string, candidate?: string} $stored
     *
     * @throws ImportReviewRefused when the stored action is unknown
     */
    public static function fromArray(array $stored): self
    {
        return match ($stored['action'] ?? null) {
            self::PICK => self::pick((string) ($stored['candidate'] ?? '')),
            self::KEEP_BOTH => self::keepBoth(),
            self::ACCEPT => self::accept(),
            self::REJECT => self::reject(),
            default => throw new ImportReviewRefused('Unknown import decision: '.json_encode($stored)),
        };
    }

    /**
     * The stored form of the decision.
     *
     * @return array{action: string, candidate?: string}
     */
    public function toArray(): array
    {
        return $this->candidate === null ? ['action' => $this->action] : ['action' => $this->action, 'candidate' => $this->candidate];
    }
}
