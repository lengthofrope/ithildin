<?php

namespace App\Querying;

use App\Querying\Tools\CommonNeighbors;
use App\Querying\Tools\FindEntity;
use App\Querying\Tools\GetNeighbors;
use App\Querying\Tools\RunCypher;
use App\Querying\Tools\SearchNotes;
use App\Querying\Tools\ShortestPath;

/**
 * The data tools the query model is offered: the five permission-filtered tools for everyone, run_cypher only for a global admin whose realm keeps query data on this machine.
 */
class AgentTools
{
    /**
     * @param FindEntity $findEntity entity lookup by name or alias
     * @param GetNeighbors $getNeighbors neighbours up to two hops
     * @param ShortestPath $shortestPath one shortest visible path
     * @param CommonNeighbors $commonNeighbors entities linked to both
     * @param SearchNotes $searchNotes hybrid note search
     * @param RunCypher $runCypher read-only Cypher for global admins
     * @param QueryDataStaysLocal $local whether the realm's query model is local
     */
    public function __construct(
        private readonly FindEntity $findEntity,
        private readonly GetNeighbors $getNeighbors,
        private readonly ShortestPath $shortestPath,
        private readonly CommonNeighbors $commonNeighbors,
        private readonly SearchNotes $searchNotes,
        private readonly RunCypher $runCypher,
        private readonly QueryDataStaysLocal $local,
    ) {
    }

    /**
     * The tools offered to the caller in the context's realm.
     *
     * @return list<AgentTool>
     */
    public function for(ToolContext $context): array
    {
        $tools = [$this->findEntity, $this->getNeighbors, $this->shortestPath, $this->commonNeighbors, $this->searchNotes];

        if ($context->user->is_global_admin && $this->local->forRealm($context->realm)) {
            $tools[] = $this->runCypher;
        }

        return $tools;
    }
}
