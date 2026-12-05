<?php

namespace App\Enrichment\Sources;

use App\Enrichment\RelatedEntity;

/**
 * Shared helpers for source clients that map a decoded answer they cannot trust to related entities.
 */
trait MapsSourceAnswer
{
    /**
     * The trimmed scalar value of the key, or '' when the item is no array or the value is missing or not scalar.
     */
    private function text(mixed $item, string $key): string
    {
        return is_array($item) && is_scalar($item[$key] ?? null) ? trim((string) $item[$key]) : '';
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
}
