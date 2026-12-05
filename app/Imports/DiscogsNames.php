<?php

namespace App\Imports;

use App\Graph\Ontology;

/**
 * Cleans the names of Discogs exports: Discogs numbers artists that share a name, as in "Oasis (2)", which is not part of the name.
 */
class DiscogsNames
{
    private const SOURCE = 'discogs';

    private const SUFFIX = '/^(.*\S)\s*\(\d+\)$/u';

    /**
     * @param Ontology $ontology the only reader of the ontology config
     */
    public function __construct(private readonly Ontology $ontology = new Ontology())
    {
    }

    /**
     * The name without a trailing " (n)" when the mapping gives the label a Discogs external id column; any other name is only trimmed.
     */
    public function clean(string $name, string $label, ImportMapping $mapping): string
    {
        $name = trim($name);

        if (! $this->hasDiscogsId($label, $mapping)) {
            return $name;
        }

        return preg_match(self::SUFFIX, $name, $parts) === 1 ? $parts[1] : $name;
    }

    /**
     * Whether the mapping has an external id column of the label with the Discogs source.
     */
    private function hasDiscogsId(string $label, ImportMapping $mapping): bool
    {
        foreach ($mapping->targets() as $target) {
            if ($target['label'] === $label && $target['source'] === self::SOURCE) {
                return true;
            }
        }

        return false;
    }
}
