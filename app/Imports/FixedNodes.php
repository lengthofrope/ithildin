<?php

namespace App\Imports;

use App\Graph\Neo4jConnection;
use App\Models\ImportBatch;
use App\Permissions\PermissionFilter;

/**
 * Resolves a fixed node picked by id for a batch: it must be a node of that label in the batch's realm that the uploader may see.
 */
class FixedNodes
{
    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param PermissionFilter $permissions the single rule for what a user may see
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly PermissionFilter $permissions,
    ) {
    }

    /**
     * The current name of the picked node.
     *
     * @throws InvalidImportMapping when the node does not exist as a visible node of that label in the batch's realm
     */
    public function name(ImportBatch $batch, string $label, string $id): string
    {
        $visible = $this->permissions->visibleNode($batch->uploader, $batch->realm, 'n');
        $rows = $this->connection->client()->run(
            sprintf('MATCH (n:`%s` {id: $id}) WHERE %s RETURN coalesce(n.name, n.title) AS name', str_replace('`', '``', $label), $visible->where),
            [...$visible->parameters, 'id' => $id],
        );

        if ($rows->count() === 0) {
            throw new InvalidImportMapping("Fixed {$label} node {$id} is not a visible {$label} of this realm.");
        }

        return (string) $rows->first()->get('name');
    }
}
