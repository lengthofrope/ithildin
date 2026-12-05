<?php

namespace App\Querying;

use App\ModelProviders\DataLocation;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\Realm;
use RuntimeException;

/**
 * Tells whether what the query model reads in a realm stays on this machine, failing closed when the query model cannot be resolved.
 */
class QueryDataStaysLocal
{
    /**
     * @param ModelClientFactory $models the single entry point for model clients
     */
    public function __construct(private readonly ModelClientFactory $models)
    {
    }

    /**
     * Whether the realm's query model runs on a provider whose data location is local; false when no query model can be resolved.
     */
    public function forRealm(Realm $realm): bool
    {
        try {
            $model = $this->models->chat(ModelRole::Query, $realm)->model();
        } catch (RuntimeException) {
            return false;
        }

        return $model->provider->data_location === DataLocation::Local;
    }
}
