<?php

namespace App\Enrichment;

use Illuminate\Contracts\Container\Container;

/**
 * Maps every enrichment source to the client that maps its answers.
 */
class EnrichmentSources
{
    /**
     * Create the registry for the given client classes, keyed by source value.
     *
     * @param  array<string, class-string<EnrichmentSourceClient>>  $clients
     */
    public function __construct(private readonly Container $container, private readonly array $clients)
    {
    }

    /**
     * The client of the source.
     */
    public function client(EnrichmentSource $source): EnrichmentSourceClient
    {
        return $this->container->make($this->clients[$source->value]);
    }
}
