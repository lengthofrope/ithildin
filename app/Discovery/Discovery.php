<?php

namespace App\Discovery;

use App\Models\Realm;
use Illuminate\Support\Facades\DB;

/**
 * Recomputes a realm's discovery suggestions and interest clusters together, so both are replaced or neither is.
 */
class Discovery
{
    /**
     * @param CommonNeighbourSuggestions $suggestions the "you might both like" computation
     * @param InterestClusters $clusters the interest cluster computation
     */
    public function __construct(
        private readonly CommonNeighbourSuggestions $suggestions,
        private readonly InterestClusters $clusters,
    ) {
    }

    /**
     * Replace the realm's suggestions and clusters in one transaction and return how many of each were stored.
     *
     * @return array{suggestions: int, clusters: int}
     */
    public function run(Realm $realm): array
    {
        return DB::transaction(fn (): array => [
            'suggestions' => $this->suggestions->compute($realm)->count(),
            'clusters' => $this->clusters->compute($realm)->count(),
        ]);
    }
}
