<?php

namespace App\Graph;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Raised after a committed graph write with origin user: the nodes one author wrote or linked in one realm, so enrichment can look at them; enrichment writes and rebuilds never raise it.
 */
final readonly class EntitiesWritten
{
    use Dispatchable;

    /**
     * @param int $realmId the realm the nodes belong to
     * @param int $authorId the user the facts come from
     * @param list<string> $nodeIds the ids of the touched nodes, survivors of merged nodes included under their own id
     */
    public function __construct(
        public int $realmId,
        public int $authorId,
        public array $nodeIds,
    ) {
    }
}
