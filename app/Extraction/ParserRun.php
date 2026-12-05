<?php

namespace App\Extraction;

/**
 * The state of one parse: items kept so far, items dropped with their reason, accepted new types and the labels of kept nodes.
 */
final class ParserRun
{
    /** @var list<array{kind: string, key: string, proposal: array<string, mixed>, suggested_match: array{id: string, label: string, name: string}|null, options: list<array{id: string, label: string, name: string}>|null, confidence: float|null, status: ExtractionItemStatus}> */
    public array $items = [];

    /** @var list<array{kind: string, key: string, reason: string, item: mixed}> */
    public array $dropped = [];

    /** @var array<string, array{kind: string, name: string, description: string}> keyed by "kind:name" */
    public array $newTypes = [];

    /** @var array<string, array{label: string, waiting: bool}> keyed by node key */
    public array $nodeLabels = [];

    /** @var array<string, true> */
    private array $keys = [];

    /**
     * Whether an item with the key was kept already.
     */
    public function hasKey(string $key): bool
    {
        return isset($this->keys[$key]);
    }

    /**
     * Keep an item, proposed or waiting for a new type.
     *
     * @param array<string, mixed> $proposal
     * @param array{id: string, label: string, name: string}|null $suggestedMatch
     * @param list<array{id: string, label: string, name: string}>|null $options the candidates of an ambiguous phrase the reviewer picks from
     */
    public function keep(string $kind, string $key, array $proposal, ?array $suggestedMatch, ?float $confidence, bool $waiting, ?array $options = null): void
    {
        $this->keys[$key] = true;
        $this->items[] = [
            'kind' => $kind,
            'key' => $key,
            'proposal' => $proposal,
            'suggested_match' => $suggestedMatch,
            'options' => $options,
            'confidence' => $confidence,
            'status' => $waiting ? ExtractionItemStatus::WaitingType : ExtractionItemStatus::Proposed,
        ];
    }

    /**
     * Report a dropped item with the reason.
     */
    public function drop(string $kind, string $key, string $reason, mixed $item): void
    {
        $this->dropped[] = ['kind' => $kind, 'key' => $key, 'reason' => $reason, 'item' => $item];
    }
}
