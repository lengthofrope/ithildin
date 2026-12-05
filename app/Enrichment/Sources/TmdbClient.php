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

/**
 * Maps a TMDB film or series to its directors or creators, main cast and genres; the id is the only thing that is sent.
 */
class TmdbClient implements EnrichmentSourceClient
{
    private const string SOURCE = 'tmdb';

    private const string ID_PATTERN = '#^(movie|tv)/([0-9]+)$#D';

    /**
     * Create the client.
     */
    public function __construct(private readonly SourceGateway $gateway)
    {
    }

    /**
     * Only works (films and series) are enriched from TMDB; people would bring their whole filmography.
     */
    public function supports(string $label, ?string $kind = null): bool
    {
        return $label === 'Work';
    }

    /**
     * Ask the film or series with its credits and map directors or creators, the first cast and the genres.
     *
     * @throws ExternalIdUnknown when the id is not `movie/{digits}` or `tv/{digits}`
     */
    public function lookup(Realm $realm, string $label, string $externalId, ?string $kind = null): SourceResult
    {
        if (preg_match(self::ID_PATTERN, $externalId, $parts) !== 1) {
            throw new ExternalIdUnknown('TMDB ids look like movie/{id} or tv/{id}.');
        }

        [, $type, $id] = $parts;

        $answer = $this->gateway->get(
            $realm,
            EnrichmentSource::Tmdb,
            $type,
            "/3/{$type}/{id}",
            $id,
            ['append_to_response' => 'credits'],
        );

        if (! isset($answer['id'])) {
            throw new SourceResponseInvalid('TMDB answered without an id.');
        }

        $related = [];
        $dropped = [];

        $makers = $type === 'movie' ? $this->directors($answer) : (array) ($answer['created_by'] ?? []);
        $makerKind = $type === 'movie' ? 'director' : 'creator';

        foreach ($makers as $maker) {
            $this->collect($related, $dropped, $this->person((array) $maker, $makerKind, 'MADE'), $makerKind);
        }

        foreach ($this->mainCast($answer) as $member) {
            $this->collect($related, $dropped, $this->person($member, 'actor', 'APPEARS_IN'), 'cast member');
        }

        foreach (array_unique(array_map(fn ($genre) => trim((string) ($genre['name'] ?? '')), (array) ($answer['genres'] ?? []))) as $name) {
            if ($name !== '') {
                $related[] = new RelatedEntity('Genre', $name, null, [], 'HAS_GENRE', RelatedEntity::TO_RELATED);
            }
        }

        return new SourceResult($related, $dropped);
    }

    /**
     * The crew members with the job Director.
     *
     * @param  array<string, mixed>  $answer
     * @return list<array<string, mixed>>
     */
    private function directors(array $answer): array
    {
        return array_values(array_filter(
            (array) ($answer['credits']['crew'] ?? []),
            fn ($member) => is_array($member) && ($member['job'] ?? null) === 'Director',
        ));
    }

    /**
     * The first `max_cast` cast members by their billing order.
     *
     * @param  array<string, mixed>  $answer
     * @return list<array<string, mixed>>
     */
    private function mainCast(array $answer): array
    {
        $cast = array_values(array_filter((array) ($answer['credits']['cast'] ?? []), 'is_array'));

        usort($cast, fn ($a, $b) => ($a['order'] ?? PHP_INT_MAX) <=> ($b['order'] ?? PHP_INT_MAX));

        return array_slice($cast, 0, (int) config('ithildin.enrichment.max_cast'));
    }

    /**
     * Add the entity to the related list, or a reason to the dropped list when it has no usable id and name.
     *
     * @param  list<RelatedEntity>  $related
     * @param  list<string>  $dropped
     */
    private function collect(array &$related, array &$dropped, ?RelatedEntity $entity, string $what): void
    {
        if ($entity === null) {
            $dropped[] = "{$what} without an id or name";

            return;
        }

        $related[] = $entity;
    }

    /**
     * A person as an Artist with its `person/{id}` TMDB id, or null without id or name.
     *
     * @param  array<string, mixed>  $item
     */
    private function person(array $item, string $kind, string $type): ?RelatedEntity
    {
        $name = trim((string) ($item['name'] ?? ''));

        if (! isset($item['id']) || ! is_int($item['id']) || $name === '') {
            return null;
        }

        return new RelatedEntity('Artist', $name, $kind, [self::SOURCE => "person/{$item['id']}"], $type, RelatedEntity::FROM_RELATED);
    }
}
