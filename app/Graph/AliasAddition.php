<?php

namespace App\Graph;

/**
 * Adding names to the aliases of one node of a realm, on behalf of a recorded amendment; a name the node already carries (normalised) is skipped.
 */
final readonly class AliasAddition
{
    /**
     * @param int $realmId the realm the node must belong to
     * @param string $nodeId the id of the node, or of a node merged into it
     * @param list<string> $names the names to add
     * @param int $amendmentId the amendment that adds them
     * @param bool $replay a rebuild replaying the amendment: a node that is no longer in the graph is skipped instead of refused
     */
    public function __construct(
        public int $realmId,
        public string $nodeId,
        public array $names,
        public int $amendmentId,
        public bool $replay = false,
    ) {
    }
}
