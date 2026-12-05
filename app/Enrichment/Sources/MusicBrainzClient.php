<?php

namespace App\Enrichment\Sources;

use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentSourceClient;
use App\Enrichment\Exceptions\ExternalIdUnknown;
use App\Enrichment\Exceptions\SourceResponseInvalid;
use App\Enrichment\RelatedEntity;
use App\Enrichment\SourceGateway;
use App\Enrichment\SourceResult;
use App\Models\Realm;
use Illuminate\Support\Str;

/**
 * Maps MusicBrainz recordings, releases and artists to their artists, label and genres; only the MBID is sent.
 */
class MusicBrainzClient implements EnrichmentSourceClient
{
    use MapsSourceAnswer;

    private const string SOURCE = 'musicbrainz';

    /**
     * Create the client.
     */
    public function __construct(private readonly SourceGateway $gateway)
    {
    }

    /**
     * Works and artists are enriched from MusicBrainz.
     */
    public function supports(string $label, ?string $kind = null): bool
    {
        return in_array($label, ['Work', 'Artist'], true);
    }

    /**
     * Ask the recording, release or artist the MBID names and map the answer.
     */
    public function lookup(Realm $realm, string $label, string $externalId, ?string $kind = null): SourceResult
    {
        if (! Str::isUuid($externalId)) {
            throw new ExternalIdUnknown("[{$externalId}] is not a MusicBrainz id.");
        }

        if ($label === 'Artist') {
            $related = [];
            $this->genres($related, $this->fetch($realm, 'artist', 'artist', $externalId, 'genres'));

            return new SourceResult($related);
        }

        return $kind === 'album' ? $this->release($realm, $externalId) : $this->recording($realm, $externalId);
    }

    /**
     * A release as one request: its credited artists, labels and genres.
     */
    private function release(Realm $realm, string $mbid): SourceResult
    {
        $release = $this->fetch($realm, 'release', 'release', $mbid, 'artist-credits+labels+genres');
        $related = [];
        $dropped = [];

        $this->artists($related, $dropped, $release);
        $this->labels($related, $dropped, $release);
        $this->genres($related, $release);

        return new SourceResult($related, $dropped);
    }

    /**
     * A recording: its credited artists and genres, plus the labels of its earliest release when it has one and MusicBrainz still knows it.
     */
    private function recording(Realm $realm, string $mbid): SourceResult
    {
        $recording = $this->fetch($realm, 'recording', 'recording', $mbid, 'artist-credits+releases+genres');
        $releaseId = $this->earliestReleaseId($recording);
        $related = [];
        $dropped = [];

        $this->artists($related, $dropped, $recording);

        if ($this->isMbid($releaseId)) {
            try {
                $this->labels($related, $dropped, $this->fetch($realm, 'release', 'release', $releaseId, 'labels'));
            } catch (ExternalIdUnknown) {
                $dropped[] = 'label of an unknown release';
            }
        }

        $this->genres($related, $recording);

        return new SourceResult($related, $dropped);
    }

    /**
     * The id of the recording's earliest dated release, or of its first listed release when none is dated; '' without releases.
     *
     * @param  array<mixed>  $recording
     */
    private function earliestReleaseId(array $recording): string
    {
        $releases = array_values(array_filter((array) ($recording['releases'] ?? []), 'is_array'));

        usort($releases, fn (array $a, array $b): int => ($this->text($a, 'date') ?: '9999') <=> ($this->text($b, 'date') ?: '9999'));

        return $this->text($releases[0] ?? null, 'id');
    }

    /**
     * One id-only request to the entity path with the given inc value.
     *
     * @return array<mixed>
     */
    private function fetch(Realm $realm, string $operation, string $entity, string $mbid, string $inc): array
    {
        $answer = $this->gateway->get(
            $realm,
            EnrichmentSource::MusicBrainz,
            $operation,
            "/ws/2/{$entity}/{id}",
            $mbid,
            ['inc' => $inc, 'fmt' => 'json'],
        );

        if (! isset($answer['id'])) {
            throw new SourceResponseInvalid('MusicBrainz answered without an id.');
        }

        return $answer;
    }

    /**
     * Whether the value is an MBID in the format the gateway accepts.
     */
    private function isMbid(string $value): bool
    {
        return preg_match(EnrichmentSource::MusicBrainz->idPattern(), $value) === 1;
    }

    /**
     * Add the credited artists as Artist entities with MADE.
     *
     * @param  list<RelatedEntity>  $related
     * @param  list<string>  $dropped
     * @param  array<mixed>  $answer
     */
    private function artists(array &$related, array &$dropped, array $answer): void
    {
        foreach ((array) ($answer['artist-credit'] ?? []) as $credit) {
            $this->collect($related, $dropped, $this->identified(is_array($credit) ? ($credit['artist'] ?? null) : null, 'Artist', null, 'MADE'), 'artist');
        }
    }

    /**
     * Add the labels of a release as Organization entities of kind label with RELEASED.
     *
     * @param  list<RelatedEntity>  $related
     * @param  list<string>  $dropped
     * @param  array<mixed>  $release
     */
    private function labels(array &$related, array &$dropped, array $release): void
    {
        foreach ((array) ($release['label-info'] ?? []) as $info) {
            $this->collect($related, $dropped, $this->identified(is_array($info) ? ($info['label'] ?? null) : null, 'Organization', 'label', 'RELEASED'), 'label');
        }
    }

    /**
     * An entity pointing at the work with its MBID, or null when the item has no MBID or no name.
     */
    private function identified(mixed $item, string $label, ?string $kind, string $type): ?RelatedEntity
    {
        $id = $this->text($item, 'id');
        $name = $this->text($item, 'name');

        if (! $this->isMbid($id) || $name === '') {
            return null;
        }

        return new RelatedEntity($label, $name, $kind, [self::SOURCE => $id], $type, RelatedEntity::FROM_RELATED);
    }

    /**
     * Add the genres of an answer as Genre entities with HAS_GENRE, each name once; genres without a name are skipped.
     *
     * @param  list<RelatedEntity>  $related
     * @param  array<mixed>  $answer
     */
    private function genres(array &$related, array $answer): void
    {
        $names = array_unique(array_map(fn (mixed $genre): string => $this->text($genre, 'name'), (array) ($answer['genres'] ?? [])));

        foreach (array_filter($names, fn (string $name): bool => $name !== '') as $name) {
            $related[] = new RelatedEntity('Genre', $name, null, [], 'HAS_GENRE', RelatedEntity::TO_RELATED);
        }
    }
}
