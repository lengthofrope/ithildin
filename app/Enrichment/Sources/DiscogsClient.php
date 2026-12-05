<?php

namespace App\Enrichment\Sources;

use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentSourceClient;
use App\Enrichment\Exceptions\SourceResponseInvalid;
use App\Enrichment\RelatedEntity;
use App\Enrichment\SourceGateway;
use App\Enrichment\SourceResult;
use App\Imports\DiscogsNames;
use App\Models\Realm;

/**
 * Maps a Discogs release to its artists, labels and genres; the release id is the only thing that is sent.
 */
class DiscogsClient implements EnrichmentSourceClient
{
    private const string SOURCE = 'discogs';

    /**
     * Create the client.
     */
    public function __construct(
        private readonly SourceGateway $gateway,
        private readonly DiscogsNames $names,
    ) {
    }

    /**
     * Only works (releases) are enriched from Discogs; artists would bring their whole discography.
     */
    public function supports(string $label, ?string $kind = null): bool
    {
        return $label === 'Work';
    }

    /**
     * Ask the release and map its artists, extra artists, labels, genres and styles.
     */
    public function lookup(Realm $realm, string $label, string $externalId, ?string $kind = null): SourceResult
    {
        $release = $this->gateway->get($realm, EnrichmentSource::Discogs, 'release', '/releases/{id}', $externalId);

        if (! isset($release['id'])) {
            throw new SourceResponseInvalid('Discogs answered without a release id.');
        }

        $related = [];
        $dropped = [];

        foreach ((array) ($release['artists'] ?? []) as $artist) {
            $this->collect($related, $dropped, $this->person($artist, 'MADE'), 'artist');
        }

        foreach ((array) ($release['extraartists'] ?? []) as $extra) {
            $role = $this->typeFromRole($this->text($extra, 'role'));

            if ($role === null) {
                $dropped[] = 'extra artist without a role';

                continue;
            }

            $this->collect($related, $dropped, $this->person($extra, $role), 'extra artist');
        }

        foreach ((array) ($release['labels'] ?? []) as $labelItem) {
            $this->collect($related, $dropped, $this->recordLabel($labelItem), 'label');
        }

        foreach ($this->genres($release) as $name) {
            $related[] = new RelatedEntity('Genre', $name, null, [], 'HAS_GENRE', RelatedEntity::TO_RELATED);
        }

        return new SourceResult($related, $dropped);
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
     * The trimmed genres and styles of the release that are text, without blanks and duplicates, in order.
     *
     * @param  array<mixed>  $release
     * @return list<string>
     */
    private function genres(array $release): array
    {
        $names = array_map(
            fn (mixed $genre): string => is_string($genre) ? trim($genre) : '',
            [...(array) ($release['genres'] ?? []), ...(array) ($release['styles'] ?? [])],
        );

        return array_values(array_unique(array_filter($names, fn (string $name): bool => $name !== '')));
    }

    /**
     * The scalar value of the key in the item as text, or an empty string when the item is no object or the value is no scalar.
     */
    private function text(mixed $item, string $key): string
    {
        return is_array($item) && is_scalar($item[$key] ?? null) ? (string) $item[$key] : '';
    }

    /**
     * An artist or extra artist as an Artist with its Discogs id, or null when it is no object or lacks an id or name.
     */
    private function person(mixed $item, string $type): ?RelatedEntity
    {
        $name = $this->names->stripNumber($this->text($item, 'name'));
        $id = $this->text($item, 'id');

        if ($id === '' || $name === '') {
            return null;
        }

        return new RelatedEntity('Artist', $name, null, [self::SOURCE => $id], $type, RelatedEntity::FROM_RELATED);
    }

    /**
     * A record label as an Organization of kind label with its Discogs id, or null when it is no object or lacks an id or name.
     */
    private function recordLabel(mixed $item): ?RelatedEntity
    {
        $name = $this->names->stripNumber($this->text($item, 'name'));
        $id = $this->text($item, 'id');

        if ($id === '' || $name === '') {
            return null;
        }

        return new RelatedEntity('Organization', $name, 'label', [self::SOURCE => $id], 'RELEASED', RelatedEntity::FROM_RELATED);
    }

    /**
     * A Discogs role such as "Produced By" as a relationship type such as PRODUCED_BY, or null when it has no letters.
     */
    private function typeFromRole(string $role): ?string
    {
        $type = trim((string) preg_replace('/[^A-Z0-9]+/', '_', strtoupper($role)), '_');

        return $type === '' ? null : $type;
    }
}
