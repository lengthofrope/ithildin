<?php

namespace App\Querying;

use App\Enrichment\EnrichmentSource;

/**
 * Every node, edge and note the tool calls of one answer returned; only these can be cited, so an invented or invisible id never reaches the answer.
 */
final class CitationLedger
{
    private const string DEFAULT_ORIGIN = 'user';

    /** @var array<string, array{id: string, label: string, name: string|null, origin: string}> */
    private array $nodes = [];

    /** @var array<string, array{id: string, type: string, from: string|null, to: string|null, origin: string, source_note_id: string|null, valid_from: string|null, valid_to: string|null, enrichment_source?: string|null, external_id?: string|null}> */
    private array $edges = [];

    /** @var array<string, array{id: string, excerpt: string, created_at: string}> */
    private array $notes = [];

    /**
     * Remember the citable items of a tool result; an error result has none.
     */
    public function record(ToolResult $result): void
    {
        foreach ($result->nodes as $node) {
            $this->nodes[$node['id']] ??= $node;
        }

        foreach ($result->edges as $edge) {
            $this->edges[$edge['id']] ??= $edge;
        }

        foreach ($result->notes as $note) {
            $this->notes[$note['id']] ??= $note;
        }
    }

    /**
     * Whether no tool call returned anything citable yet.
     */
    public function isEmpty(): bool
    {
        return $this->nodes === [] && $this->edges === [] && $this->notes === [];
    }

    /**
     * The citations for the ids the model cited, nodes then edges then notes, each once and in the cited order; ids no tool returned are dropped.
     *
     * @param list<mixed> $nodeIds
     * @param list<mixed> $edgeIds
     * @param list<mixed> $noteIds
     * @return list<Citation>
     */
    public function cite(array $nodeIds, array $edgeIds, array $noteIds): array
    {
        $citations = [];

        foreach ($this->known($nodeIds, $this->nodes) as $node) {
            $citations[] = new Citation(Citation::KIND_NODE, $node['id'], $this->nodeLabel($node), $node['origin'] ?: self::DEFAULT_ORIGIN, $node['label']);
        }

        foreach ($this->known($edgeIds, $this->edges) as $edge) {
            $citations[] = new Citation(Citation::KIND_EDGE, $edge['id'], $this->edgeLabel($edge), $edge['origin'] ?: self::DEFAULT_ORIGIN, source: $this->sourceName($edge['enrichment_source'] ?? null));
        }

        foreach ($this->known($noteIds, $this->notes) as $note) {
            $citations[] = new Citation(Citation::KIND_NOTE, $note['id'], $note['excerpt'], self::DEFAULT_ORIGIN);
        }

        return $citations;
    }

    /**
     * The recorded items for the cited ids, each once and in the cited order.
     *
     * @template T of array
     *
     * @param list<mixed> $ids
     * @param array<string, T> $recorded
     * @return list<T>
     */
    private function known(array $ids, array $recorded): array
    {
        $found = [];

        foreach ($ids as $id) {
            $key = is_scalar($id) ? trim((string) $id) : '';

            if (isset($recorded[$key])) {
                $found[$key] = $recorded[$key];
            }
        }

        return array_values($found);
    }

    /**
     * The shown name of the external database an enrichment edge came from, null for no or an unknown source.
     */
    private function sourceName(?string $stored): ?string
    {
        return $stored === null ? null : EnrichmentSource::tryFrom($stored)?->label();
    }

    /**
     * The name of a node, else its label.
     *
     * @param array{id: string, label: string, name: string|null, origin: string} $node
     */
    private function nodeLabel(array $node): string
    {
        return $node['name'] ?? $node['label'];
    }

    /**
     * "from TYPE to" with the names of the end nodes when a tool returned both, else the type.
     *
     * @param array{id: string, type: string, from: string|null, to: string|null, origin: string, source_note_id: string|null, valid_from: string|null, valid_to: string|null, enrichment_source?: string|null, external_id?: string|null} $edge
     */
    private function edgeLabel(array $edge): string
    {
        $from = $this->nodes[$edge['from'] ?? ''] ?? null;
        $to = $this->nodes[$edge['to'] ?? ''] ?? null;

        if ($from === null || $to === null) {
            return $edge['type'];
        }

        return sprintf('%s %s %s', $this->nodeLabel($from), $edge['type'], $this->nodeLabel($to));
    }
}
