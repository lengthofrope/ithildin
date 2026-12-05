<?php

namespace App\Querying\Tools;

use App\Graph\CypherRefused;
use App\Graph\ReadOnlyCypher;
use App\Querying\AgentTool;
use App\Querying\QueryDataStaysLocal;
use App\Querying\ToolArguments;
use App\Querying\ToolContext;
use App\Querying\ToolResult;

/**
 * Lets a global admin's local query model run a read-only Cypher query, cut at a row limit (ADR-013); its rows are not realm-filtered, so it never runs for an external query model.
 */
final class RunCypher implements AgentTool
{
    public const ROW_LIMIT = 100;

    private const NOT_CITABLE_LABELS = ['Note', 'NoteChunk'];

    /**
     * @param ReadOnlyCypher $cypher runs the query without ever changing the graph
     * @param QueryDataStaysLocal $local whether the realm's query model keeps the rows on this machine
     */
    public function __construct(private readonly ReadOnlyCypher $cypher, private readonly QueryDataStaysLocal $local)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'run_cypher';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return sprintf('Run a read-only Cypher query on the graph and get at most %d rows. Use it only when the other tools cannot answer.', self::ROW_LIMIT);
    }

    /**
     * {@inheritDoc}
     */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'A read-only Cypher query; writes are refused.'],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function run(ToolContext $context, array $arguments): ToolResult
    {
        if (! $context->user->is_global_admin) {
            return ToolResult::error('run_cypher is only available to global admins.');
        }

        if (! $this->local->forRealm($context->realm)) {
            return ToolResult::error('run_cypher is only available when the query model of this realm runs locally.');
        }

        $invalid = ToolArguments::validate($this->parameters(), $arguments);

        if ($invalid !== null) {
            return $invalid;
        }

        try {
            $result = $this->cypher->run($arguments['query'], self::ROW_LIMIT);
        } catch (CypherRefused $e) {
            return ToolResult::error('The query was refused: '.$e->getMessage());
        }

        $note = $result->truncated ? ['note' => sprintf('cut at %d rows', self::ROW_LIMIT)] : [];
        $data = [...$note, 'columns' => $result->columns, 'rows' => $result->rows];

        $nodes = [];
        $edges = [];
        $this->collectCitable($result->rows, $context->realm->id, $nodes, $edges);

        return ToolResult::data($data, array_values($nodes), array_values($edges));
    }

    /**
     * Walk plain result values and keep, once per id, every entity node and relationship of the realm; note and chunk nodes are not entities and other realms are never cited.
     *
     * @param mixed $value a plain value from ReadOnlyCypher
     * @param int $realmId the context realm
     * @param array<string, array{id: string, label: string, name: string|null, origin: string}> $nodes citable nodes by id
     * @param array<string, array{id: string, type: string, from: string|null, to: string|null, origin: string, source_note_id: string|null, valid_from: string|null, valid_to: string|null}> $edges citable edges by id
     */
    private function collectCitable(mixed $value, int $realmId, array &$nodes, array &$edges): void
    {
        if (! is_array($value)) {
            return;
        }

        $properties = $value['properties'] ?? null;

        if ($this->isCitableInRealm($properties, $realmId)) {
            if (is_array($value['labels'] ?? null) && array_intersect($value['labels'], self::NOT_CITABLE_LABELS) === []) {
                $nodes[(string) $properties['id']] ??= [
                    'id' => (string) $properties['id'],
                    'label' => (string) ($value['labels'][0] ?? ''),
                    'name' => $properties['name'] ?? $properties['title'] ?? null,
                    'origin' => (string) ($properties['origin'] ?? 'user'),
                ];
            } elseif (is_string($value['type'] ?? null) && ! isset($value['labels'])) {
                $edges[(string) $properties['id']] ??= [
                    'id' => (string) $properties['id'],
                    'type' => $value['type'],
                    'from' => null,
                    'to' => null,
                    'origin' => (string) ($properties['origin'] ?? 'user'),
                    'source_note_id' => $properties['source_note_id'] ?? null,
                    'valid_from' => $properties['valid_from'] ?? null,
                    'valid_to' => $properties['valid_to'] ?? null,
                ];
            }
        }

        foreach ($value as $key => $child) {
            if ($key !== 'properties') {
                $this->collectCitable($child, $realmId, $nodes, $edges);
            }
        }
    }

    /**
     * Whether the properties belong to an item of the realm that the permission filter would let even an admin see: it has an id, is not withdrawn and does not cross into a linked realm.
     *
     * @param mixed $properties the properties of a plain node or relationship value
     * @param int $realmId the context realm
     */
    private function isCitableInRealm(mixed $properties, int $realmId): bool
    {
        return is_array($properties)
            && isset($properties['id'])
            && (int) ($properties['realm_id'] ?? 0) === $realmId
            && ($properties['withdrawn_at'] ?? null) === null
            && ($properties['linked_realm_id'] ?? null) === null;
    }
}
