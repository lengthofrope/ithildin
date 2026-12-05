<?php

namespace App\Imports;

/**
 * The outcome of matching one entity against the nodes of its realm.
 */
final readonly class EntityMatch
{
    /**
     * @param MatchStatus $status new, matched or conflict
     * @param list<array{id: string, name: string, aliases: list<string>, external_ids: list<string>}> $candidates the existing nodes considered
     */
    public function __construct(
        public MatchStatus $status,
        public array $candidates = [],
    ) {
    }

    /**
     * The id of the matched node, or null when the entity is new or a conflict.
     */
    public function id(): ?string
    {
        return $this->status === MatchStatus::Matched ? $this->candidates[0]['id'] : null;
    }
}
