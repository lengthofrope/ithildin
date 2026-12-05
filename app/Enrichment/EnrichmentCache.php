<?php

namespace App\Enrichment;

use Illuminate\Contracts\Cache\Repository;

/**
 * Keeps source answers per source and url for cache_days, shared across realms because an answer holds no personal data.
 */
class EnrichmentCache
{
    /**
     * Create the cache over the application cache store.
     */
    public function __construct(
        private readonly Repository $store,
    ) {
    }

    /**
     * The cached answer for the url, or null when none is kept.
     *
     * @return array<mixed>|null
     */
    public function get(EnrichmentSource $source, string $url): ?array
    {
        $answer = $this->store->get($this->key($source, $url));

        return is_array($answer) ? $answer : null;
    }

    /**
     * Keep the answer for the url for cache_days.
     *
     * @param  array<mixed>  $answer
     */
    public function put(EnrichmentSource $source, string $url, array $answer): void
    {
        $this->store->put($this->key($source, $url), $answer, now()->addDays((int) config('ithildin.enrichment.cache_days')));
    }

    /**
     * The store key of a url at a source.
     */
    private function key(EnrichmentSource $source, string $url): string
    {
        return "enrichment:{$source->value}:".hash('sha256', $url);
    }
}
