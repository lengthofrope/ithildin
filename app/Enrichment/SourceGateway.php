<?php

namespace App\Enrichment;

use App\Enrichment\Exceptions\ExternalIdMalformed;
use App\Enrichment\Exceptions\ExternalIdUnknown;
use App\Enrichment\Exceptions\LocalBudgetSpent;
use App\Enrichment\Exceptions\SourceFailure;
use App\Enrichment\Exceptions\SourceInactive;
use App\Enrichment\Exceptions\SourceRateLimited;
use App\Enrichment\Exceptions\SourceRefused;
use App\Enrichment\Exceptions\SourceResponseInvalid;
use App\Enrichment\Exceptions\SourceUnavailable;
use App\Models\Realm;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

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
     * Whether this gateway only serves cached answers and never sends.
     */
    private bool $cacheOnly = false;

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
     * A copy of the gateway that only serves cached answers, whatever the settings, and throws on a miss without sending (used by the eval).
     */
    public function cacheOnly(): self
    {
        $gateway = clone $this;
        $gateway->cacheOnly = true;

        return $gateway;
    }

    /**
     * Look the external id up at the source and return the decoded JSON answer.
     *
     * @param  array<string, string>  $query
     * @return array<mixed>
     *
     * @throws InvalidArgumentException when the template or query is not allowed
     * @throws ExternalIdMalformed when the external id is not in the source's format
     * @throws SourceFailure when the source is inactive, rate limited or gave no usable answer
     */
    public function get(Realm $realm, EnrichmentSource $source, string $operation, string $pathTemplate, string $externalId, array $query = []): array
    {
        $url = $this->url($source, $pathTemplate, $externalId, $query);

        if ($this->cacheOnly) {
            return $this->cache->get($source, $url)
                ?? throw new SourceInactive("{$source->label()} has no recorded answer for this lookup and the gateway serves only from the cache.");
        }

        if (! $this->settings->isActive($source)) {
            throw new SourceInactive("{$source->label()} enrichment is switched off or lacks its key.");
        }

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
     * The full url of a lookup: the source host, the template with the url-encoded id and the whitelisted query.
     *
     * @param  array<string, string>  $query
     *
     * @throws InvalidArgumentException when the template or query is not allowed
     * @throws ExternalIdMalformed when the external id is not in the source's format
     */
    public function url(EnrichmentSource $source, string $pathTemplate, string $externalId, array $query = []): string
    {
        $this->assertTemplate($pathTemplate);
        $this->assertQuery($source, $query);
        $this->assertExternalId($source, $externalId);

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
     * Count the request against the source's local budget and refuse it when that count goes over the budget. Counting
     * and checking are one atomic increment, so concurrent workers cannot all pass a check before any of them counts;
     * RateLimiter::attempt() checks first and counts after, which leaves that gap open.
     *
     * @throws LocalBudgetSpent
     * @throws RuntimeException when the source has no complete rate config
     */
    private function spendBudget(EnrichmentSource $source): void
    {
        [$attempts, $seconds] = $this->rate($source);
        $key = "enrichment-rate:{$source->value}";

        if ($this->limiter->hit($key, $seconds) > $attempts) {
            $wait = max(1, $this->limiter->availableIn($key));

            throw new LocalBudgetSpent("The local {$source->label()} budget is spent; wait {$wait} seconds.", $wait);
        }
    }

    /**
     * The attempts and window in seconds of the source's local budget.
     *
     * @return array{int, int}
     *
     * @throws RuntimeException when either is missing or not a positive whole number
     */
    private function rate(EnrichmentSource $source): array
    {
        $path = "ithildin.enrichment.rate.{$source->value}";
        $rate = config($path);
        $attempts = is_array($rate) ? filter_var($rate['attempts'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        $seconds = is_array($rate) ? filter_var($rate['seconds'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

        if ($attempts === false || $seconds === false) {
            throw new RuntimeException("{$source->label()} has no complete local rate budget: set {$path}.attempts and {$path}.seconds to positive whole numbers.");
        }

        return [$attempts, $seconds];
    }

    /**
     * Send the request and log it, success or failure, returning the decoded answer.
     *
     * @return array<mixed>
     *
     * @throws SourceFailure
     */
    private function send(Realm $realm, EnrichmentSource $source, string $operation, string $externalId, string $url): array
    {
        $started = hrtime(true);
        $status = null;

        try {
            $response = $this->request($source, $url);
            $status = $response->status();
            $answer = $this->answer($source, $response);
        } catch (SourceFailure $failure) {
            $this->log->write($realm, $source, $operation, $externalId, $status, $this->elapsedMs($started), $failure);

            throw $failure;
        }

        $this->log->write($realm, $source, $operation, $externalId, $status, $this->elapsedMs($started));

        return $answer;
    }

    /**
     * Send the GET request with the user agent and the source's auth header, never following a redirect so the key and id go nowhere but the source host.
     *
     * @throws SourceUnavailable when the source timed out or could not be reached
     */
    private function request(EnrichmentSource $source, string $url): Response
    {
        try {
            return Http::withUserAgent($this->settings->userAgent())
                ->withHeaders($this->authorization($source))
                ->acceptJson()
                ->withoutRedirecting()
                ->timeout((int) config('ithildin.enrichment.timeout'))
                ->get($url);
        } catch (ConnectionException $failure) {
            throw new SourceUnavailable("{$source->label()} could not be reached: {$failure->getMessage()}", previous: $failure);
        }
    }

    /**
     * The decoded answer of a successful response, or the typed failure for any other.
     *
     * @return array<mixed>
     *
     * @throws SourceFailure
     */
    private function answer(EnrichmentSource $source, Response $response): array
    {
        $label = $source->label();
        $status = $response->status();

        if ($status === 429) {
            $retryAfter = $this->retryAfter($response->header('Retry-After'));

            throw new SourceRateLimited("{$label} answered 429 Too Many Requests.", $retryAfter);
        }

        if ($status >= 500) {
            throw new SourceUnavailable("{$label} answered {$status}.");
        }

        if ($status === 404) {
            throw new ExternalIdUnknown("{$label} does not know this id.");
        }

        if ($status === 401 || $status === 403) {
            throw new SourceRefused("{$label} refused the key ({$status}).");
        }

        if (! $response->successful()) {
            throw new SourceResponseInvalid("{$label} answered with the unexpected status {$status}.");
        }

        $answer = $response->json();

        if (! is_array($answer)) {
            throw new SourceResponseInvalid("{$label} did not answer with JSON.");
        }

        return $answer;
    }

    /**
     * The seconds to wait from a Retry-After header in seconds or as an HTTP date, or null when absent or unreadable.
     */
    private function retryAfter(string $header): ?int
    {
        $header = trim($header);

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $time = $header === '' ? false : strtotime($header);

        return $time === false ? null : max(0, $time - now()->getTimestamp());
    }

    /**
     * Milliseconds since the given hrtime.
     */
    private function elapsedMs(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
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
     * Refuse an external id that does not match the source's format in full.
     *
     * @throws ExternalIdMalformed
     */
    private function assertExternalId(EnrichmentSource $source, string $externalId): void
    {
        if (preg_match($source->idPattern(), $externalId) !== 1) {
            throw new ExternalIdMalformed("The {$source->label()} id [{$externalId}] does not match the format {$source->idPattern()}.");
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
