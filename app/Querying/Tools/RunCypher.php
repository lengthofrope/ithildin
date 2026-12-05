<?php

namespace App\Querying\Tools;

use App\Graph\CypherRefused;
use App\Graph\ReadOnlyCypher;
use App\Querying\AgentTool;
use App\Querying\ToolArguments;
use App\Querying\ToolContext;
use App\Querying\ToolResult;

/**
 * Lets a global admin's query model run a read-only Cypher query, cut at a row limit (ADR-013).
 */
final class RunCypher implements AgentTool
{
    public const ROW_LIMIT = 100;

    /**
     * @param ReadOnlyCypher $cypher runs the query without ever changing the graph
     */
    public function __construct(private readonly ReadOnlyCypher $cypher)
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

        $invalid = ToolArguments::validate($this->parameters(), $arguments);

        if ($invalid !== null) {
            return $invalid;
        }

        try {
            $result = $this->cypher->run($arguments['query'], self::ROW_LIMIT);
        } catch (CypherRefused $e) {
            return ToolResult::error('The query was refused: '.$e->getMessage());
        }

        $data = ['columns' => $result->columns, 'rows' => $result->rows];

        if ($result->truncated) {
            $data['note'] = sprintf('cut at %d rows', self::ROW_LIMIT);
        }

        return ToolResult::data($data);
    }
}
