<?php

namespace App\Graph;

/**
 * Hiding one edge of a realm for everyone but its subject and admins, or showing it again, on behalf of a recorded amendment; the edge keeps every other property.
 */
final readonly class EdgeHiding
{
    /**
     * @param int $realmId the realm the edge must belong to
     * @param string $edgeId the id of the edge to hide or show
     * @param int|null $hiddenFor the user the edge stays visible to besides admins; null shows the edge to everyone again
     * @param int $amendmentId the amendment that hides or shows the edge
     * @param bool $replay a rebuild replaying the amendment: an edge that is no longer in the graph is skipped instead of refused
     */
    public function __construct(
        public int $realmId,
        public string $edgeId,
        public ?int $hiddenFor,
        public int $amendmentId,
        public bool $replay = false,
    ) {
    }
}
