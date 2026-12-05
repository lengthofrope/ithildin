<?php

namespace App\Graph;

use DateTimeInterface;

/**
 * Closing one edge of a realm at a moment, on behalf of a recorded amendment; the edge keeps every other property.
 */
final readonly class EdgeClosure
{
    /**
     * @param int $realmId the realm the edge must belong to
     * @param string $edgeId the id of the edge to close
     * @param DateTimeInterface $validTo when the fact stops holding; must lie after its start
     * @param int $amendmentId the amendment that closes the edge
     * @param bool $replay a rebuild replaying the amendment: an edge that is no longer in the graph is skipped instead of refused
     */
    public function __construct(
        public int $realmId,
        public string $edgeId,
        public DateTimeInterface $validTo,
        public int $amendmentId,
        public bool $replay = false,
    ) {
    }
}
