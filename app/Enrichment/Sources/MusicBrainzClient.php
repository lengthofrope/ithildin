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
            return new SourceResult($this->genres($this->fetch($realm, 'artist', 'artist', $externalId, 'genres')), []);
        }

        return $kind === 'album' ? $this->release($realm, $externalId) : $this->recording($realm, $externalId);
    }

    /**
     * A release as one request: its credited artists, labels and genres.
     */
    private function release(Realm $realm, string $mbid): SourceResult
    {
        $release = $this->fetch($realm, 'release', 'release', $mbid, 'artist-credits+labels+genres');

        return new SourceResult([...$this->artists($release), ...$this->labels($release), ...$this->genres($release)], []);
    }

    /**
     * A recording: its credited artists and genres, plus the labels of its first release when it has one.
     */
    private function recording(Realm $realm, string $mbid): SourceResult
    {
        $recording = $this->fetch($realm, 'recording', 'recording', $mbid, 'artist-credits+releases+genres');
        $releaseId = $recording['releases'][0]['id'] ?? null;
        $labels = [];

        if (is_string($releaseId) && Str::isUuid($releaseId)) {
            $labels = $this->labels($this->fetch($realm, 'release', 'release', $releaseId, 'labels'));
        }

        return new SourceResult([...$this->artists($recording), ...$labels, ...$this->genres($recording)], []);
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
     * The credited artists as Artist entities with MADE.
     *
     * @param  array<mixed>  $answer
     * @return list<RelatedEntity>
     */
    private function artists(array $answer): array
    {
        $artists = [];

        foreach ((array) ($answer['artist-credit'] ?? []) as $credit) {
            $id = $credit['artist']['id'] ?? null;
            $name = trim((string) ($credit['artist']['name'] ?? ''));

            if (is_string($id) && $name !== '') {
                $artists[] = new RelatedEntity('Artist', $name, null, [self::SOURCE => $id], 'MADE', RelatedEntity::FROM_RELATED);
            }
        }

        return $artists;
    }

    /**
     * The labels of a release as Organization entities of kind label with RELEASED.
     *
     * @param  array<mixed>  $release
     * @return list<RelatedEntity>
     */
    private function labels(array $release): array
    {
        $labels = [];

        foreach ((array) ($release['label-info'] ?? []) as $info) {
            $id = $info['label']['id'] ?? null;
            $name = trim((string) ($info['label']['name'] ?? ''));

            if (is_string($id) && $name !== '') {
                $labels[] = new RelatedEntity('Organization', $name, 'label', [self::SOURCE => $id], 'RELEASED', RelatedEntity::FROM_RELATED);
            }
        }

        return $labels;
    }

    /**
     * The genres of an answer as Genre entities with HAS_GENRE.
     *
     * @param  array<mixed>  $answer
     * @return list<RelatedEntity>
     */
    private function genres(array $answer): array
    {
        $genres = [];

        foreach ((array) ($answer['genres'] ?? []) as $genre) {
            $name = trim((string) ($genre['name'] ?? ''));

            if ($name !== '') {
                $genres[] = new RelatedEntity('Genre', $name, null, [], 'HAS_GENRE', RelatedEntity::TO_RELATED);
            }
        }

        return $genres;
    }
}
