<?php

namespace App\Querying;

/**
 * The data tool calls made for one answer: name, arguments, how many nodes, edges and notes came back and the error, if any.
 */
final class ToolCallLog
{
    /**
     * @param list<array{name: string, arguments: array<mixed>, nodes: int, edges: int, notes: int, note_ids: list<string>, error: string|null}> $entries calls made earlier for the same answer
     */
    public function __construct(private array $entries = [])
    {
    }

    /**
     * Add a call and its result.
     *
     * @param array<mixed> $arguments
     */
    public function add(string $name, array $arguments, ToolResult $result): void
    {
        $this->entries[] = [
            'name' => $name,
            'arguments' => $arguments,
            'nodes' => count($result->nodes),
            'edges' => count($result->edges),
            'notes' => count($result->notes),
            'note_ids' => array_column($result->notes, 'id'),
            'error' => $result->error ? (string) (json_decode($result->payload, true)['error'] ?? $result->payload) : null,
        ];
    }

    /**
     * The calls in order.
     *
     * @return list<array{name: string, arguments: array<mixed>, nodes: int, edges: int, notes: int, note_ids: list<string>, error: string|null}>
     */
    public function entries(): array
    {
        return $this->entries;
    }
}
