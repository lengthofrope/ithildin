<?php

namespace App\Enrichment;

use App\Enrichment\Exceptions\SourceRateLimited;
use App\Models\Realm;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * The only door to the outside for enrichment: sends id-only GET requests to a source from a fixed path template and whitelisted query values.
 */
class SourceGateway
{
    /**
     * Query keys each source accepts, with the only values allowed for each.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const array QUERY_WHITELIST = [
        'discogs' => [],
        'tmdb' => [
            'append_to_response' => ['credits'],
        ],
        'musicbrainz' => [
            'inc' => [
                'artist-credits+labels+genres',
                'artist-credits+releases+genres',
                'labels',
                'genres',
            ],
            'fmt' => ['json'],
        ],
    ];

    /**
     * Create the gateway.
     */
    public function __construct(
        private readonly EnrichmentSettings $settings,
        private readonly EnrichmentCache $cache,
        private readonly EnrichmentCallLog $log,
        private readonly RateLimiter $limiter,
    ) {
    }

    /**
     * Look the external id up at the source and return the decoded JSON answer.
     *
     * @param  array<string, string>  $query
     * @return array<mixed>
     *
     * @throws InvalidArgumentException when the template or query is not allowed
     */
    public function get(Realm $realm, EnrichmentSource $source, string $operation, string $pathTemplate, string $externalId, array $query = []): array
    {
        $url = $this->url($source, $pathTemplate, $externalId, $query);
        $cached = $this->cache->get($source, $url);

        if ($cached !== null) {
            return $cached;
        }

        $this->spendBudget($source);
        $answer = $this->send($realm, $source, $operation, $externalId, $url);
        $this->cache->put($source, $url, $answer);

        return $answer;
    }

    /**
     * Count the request against the source's local budget, refusing it when the budget is spent.
     *
     * @throws SourceRateLimited
     */
    private function spendBudget(EnrichmentSource $source): void
    {
        $rate = config("ithildin.enrichment.rate.{$source->value}");
        $key = "enrichment-rate:{$source->value}";

        if ($this->limiter->tooManyAttempts($key, (int) $rate['attempts'])) {
            $wait = max(1, $this->limiter->availableIn($key));

            throw new SourceRateLimited("The local {$source->label()} budget is spent; wait {$wait} seconds.", $wait);
        }

        $this->limiter->hit($key, (int) $rate['seconds']);
    }

    /**
     * Send the request and log it, returning the decoded answer.
     *
     * @return array<mixed>
     */
    private function send(Realm $realm, EnrichmentSource $source, string $operation, string $externalId, string $url): array
    {
        $started = hrtime(true);

        $response = Http::withUserAgent($this->settings->userAgent())
            ->withHeaders($this->authorization($source))
            ->acceptJson()
            ->timeout((int) config('ithildin.enrichment.timeout'))
            ->get($url);

        $this->log->write($realm, $source, $operation, $externalId, $response->status(), $this->elapsedMs($started));

        return $response->json();
    }

    /**
     * Milliseconds since the given hrtime.
     */
    private function elapsedMs(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }

    /**
     * The full url of a lookup: the source host, the template with the url-encoded id and the whitelisted query.
     *
     * @param  array<string, string>  $query
     *
     * @throws InvalidArgumentException when the template or query is not allowed
     */
    public function url(EnrichmentSource $source, string $pathTemplate, string $externalId, array $query = []): string
    {
        $this->assertTemplate($pathTemplate);
        $this->assertQuery($source, $query);

        $url = 'https://'.$source->host().str_replace('{id}', rawurlencode($externalId), $pathTemplate);

        if ($query === []) {
            return $url;
        }

        return $url.'?'.implode('&', array_map(
            fn (string $key, string $value): string => "{$key}={$value}",
            array_keys($query),
            $query,
        ));
    }

    /**
     * Refuse a template that is not an absolute path of plain segments with exactly one id placeholder.
     *
     * @throws InvalidArgumentException
     */
    private function assertTemplate(string $pathTemplate): void
    {
        $segments = explode('/', $pathTemplate);
        $valid = str_starts_with($pathTemplate, '/')
            && substr_count($pathTemplate, '{id}') === 1
            && preg_match('#^(/[A-Za-z0-9_\-]*(\{id\})?[A-Za-z0-9_\-]*)+$#', $pathTemplate) === 1
            && ! in_array('..', $segments, true);

        if (! $valid) {
            throw new InvalidArgumentException("The path template [{$pathTemplate}] must be a plain path with one {id} placeholder.");
        }
    }

    /**
     * Refuse a query key the source does not whitelist, or a value other than its fixed ones.
     *
     * @param  array<string, string>  $query
     *
     * @throws InvalidArgumentException
     */
    private function assertQuery(EnrichmentSource $source, array $query): void
    {
        $allowed = self::QUERY_WHITELIST[$source->value];

        foreach ($query as $key => $value) {
            if (! in_array($value, $allowed[$key] ?? [], true)) {
                throw new InvalidArgumentException("{$source->label()} does not accept the query [{$key}={$value}].");
            }
        }
    }

    /**
     * The auth header of the source: the Discogs personal access token or the TMDB read access token; MusicBrainz needs none.
     *
     * @return array<string, string>
     */
    private function authorization(EnrichmentSource $source): array
    {
        $key = $this->settings->record($source)->api_key;

        return match ($source) {
            EnrichmentSource::Discogs => ['Authorization' => "Discogs token={$key}"],
            EnrichmentSource::Tmdb => ['Authorization' => "Bearer {$key}"],
            EnrichmentSource::MusicBrainz => [],
        };
    }
}
