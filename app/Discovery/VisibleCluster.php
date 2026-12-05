<?php

namespace App\Discovery;

use Carbon\CarbonInterface;

/**
 * A stored interest cluster as one viewer may see it: only the members and interests whose basis edges pass the permission filter.
 */
final readonly class VisibleCluster
{
    /**
     * @param int $id the stored cluster
     * @param list<array{id: string, name: string}> $members the visible members, in stored order
     * @param list<array{id: string, label: string, name: string}> $interests the visible shared interests, in stored order
     * @param CarbonInterface $computedAt when the discovery job computed the cluster
     */
    public function __construct(
        public int $id,
        public array $members,
        public array $interests,
        public CarbonInterface $computedAt,
    ) {
    }
}
