<?php

namespace App\Querying\Tools;

use App\Graph\NodeSearch;
use App\Querying\AgentTool;
use App\Querying\ToolArguments;
use App\Querying\ToolContext;
use App\Querying\ToolResult;

/**
 * Finds the entities of the realm the caller may see by name or alias, so the model gets the ids the other graph tools take.
 */
final class FindEntity implements AgentTool
{
    /**
     * @param NodeSearch $search the fulltext search on names and aliases, filtered by the permission filter
     */
    public function __construct(private readonly NodeSearch $search)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'find_entity';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return sprintf('Find people, works, artists, places and other entities by name or alias; returns at most %d with their ids for the other graph tools.', NodeSearch::LIMIT);
    }

    /**
     * {@inheritDoc}
     */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'description' => 'The name or the start of it, such as "Portis" for Portishead.'],
            ],
            'required' => ['name'],
            'additionalProperties' => false,
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function run(ToolContext $context, array $arguments): ToolResult
    {
        $invalid = ToolArguments::validate($this->parameters(), $arguments);

        if ($invalid !== null) {
            return $invalid;
        }

        $found = $this->search->anyLabel($context->user, $context->realm, $arguments['name']);

        return ToolResult::data(
            ['entities' => array_map(fn (array $node) => ['id' => $node['id'], 'label' => $node['label'], 'name' => $node['name'], 'aliases' => $node['aliases']], $found)],
            array_map(fn (array $node) => ['id' => $node['id'], 'label' => $node['label'], 'name' => $node['name'], 'origin' => $node['origin']], $found),
        );
    }
}
