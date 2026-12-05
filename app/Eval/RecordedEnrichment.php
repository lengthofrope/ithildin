<?php

namespace App\Eval;

use App\Enrichment\EnrichmentCache;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentStatus;
use App\Enrichment\Exceptions\SourceFailure;
use App\Enrichment\Enricher;
use App\Enrichment\SourceGateway;
use App\Graph\Neo4jConnection;
use App\Models\Enrichment;
use App\Models\Realm;
use InvalidArgumentException;

/**
 * Enriches the works of an eval realm from the recorded source answers in `evals/fixtures/enrichment`: the recordings are put in the enrichment cache and the enricher runs on a gateway that only serves that cache, so nothing is sent.
 */
class RecordedEnrichment
{
    public const DIRECTORY = 'evals/fixtures/enrichment';

    /**
     * @param EnrichmentCache $cache the cache the recordings are put in
     * @param Neo4jConnection $connection the app's Neo4j client binding
     */
    public function __construct(
        private readonly EnrichmentCache $cache,
        private readonly Neo4jConnection $connection,
    ) {
    }

    /**
     * Seed the cache from the recordings, queue a row per work and external id that has none and enrich the queued rows of the realm; a second run finds every row done and changes nothing.
     *
     * @throws SourceFailure when a work has an external id without a recording (the cache-only gateway refuses it) or a recording is unusable
     * @throws InvalidArgumentException when a recording's file name is not a valid lookup
     */
    public function enrich(Realm $realm): void
    {
        $gateway = app(SourceGateway::class);
        $this->seed($gateway);

        app()->instance(SourceGateway::class, $gateway->cacheOnly());

        try {
            $enricher = app()->makeWith(Enricher::class, ['settings' => app(EvalEnrichmentSettings::class)]);

            foreach ($this->queue($realm) as $row) {
                $enricher->enrich($row);
            }
        } finally {
            app()->instance(SourceGateway::class, $gateway);
        }
    }

    /**
     * Put every recording in the cache under the url the gateway would ask for.
     */
    private function seed(SourceGateway $gateway): void
    {
        foreach (glob(base_path(self::DIRECTORY.'/discogs/release-*.json')) ?: [] as $file) {
            $id = substr(basename($file, '.json'), strlen('release-'));
            $this->cache->put(EnrichmentSource::Discogs, $gateway->url(EnrichmentSource::Discogs, '/releases/{id}', $id), $this->read($file));
        }

        foreach (glob(base_path(self::DIRECTORY.'/tmdb/*-*.json')) ?: [] as $file) {
            [$type, $id] = explode('-', basename($file, '.json'), 2);
            $url = $gateway->url(EnrichmentSource::Tmdb, "/3/{$type}/{id}", $id, ['append_to_response' => 'credits']);
            $this->cache->put(EnrichmentSource::Tmdb, $url, $this->read($file));
        }
    }

    /**
     * Create the rows the realm's works with a Discogs or TMDB id do not have yet and return the rows still queued.
     *
     * @return list<Enrichment>
     */
    private function queue(Realm $realm): array
    {
        $works = $this->connection->client()->run(
            'MATCH (n:Work {realm_id: $realm}) WHERE n.created_by_enrichment IS NULL AND size(coalesce(n.external_ids, [])) > 0 RETURN n.id AS id, n.external_ids AS external_ids ORDER BY n.id',
            ['realm' => $realm->id],
        );

        foreach ($works as $work) {
            foreach ($work->get('external_ids') as $externalId) {
                [$prefix, $value] = array_pad(explode(':', (string) $externalId, 2), 2, '');
                $source = EnrichmentSource::tryFrom($prefix);

                if ($source !== null && $source !== EnrichmentSource::MusicBrainz && $value !== '') {
                    Enrichment::query()->createOrFirst(
                        ['realm_id' => $realm->id, 'node_id' => $work->get('id'), 'source' => $source, 'external_id' => $value],
                        ['label' => 'Work'],
                    );
                }
            }
        }

        return Enrichment::query()->where('realm_id', $realm->id)->where('status', EnrichmentStatus::Queued)->orderBy('id')->get()->all();
    }

    /**
     * Decode a recording.
     *
     * @return array<mixed>
     *
     * @throws \JsonException
     */
    private function read(string $file): array
    {
        return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }
}
