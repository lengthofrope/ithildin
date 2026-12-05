<?php

namespace App\Imports;

use App\Graph\Ontology;

/**
 * Cleans the names of Discogs exports: Discogs numbers artists and labels that share a name, as in "Oasis (2)", which is not part of the name; titles are never numbered.
 */
class DiscogsNames
{
    private const SOURCE = 'discogs';

    private const NUMBERED_LABELS = ['Artist', 'Organization'];

    private const SUFFIX = '/^(.*\S)\s*\(\d+\)$/u';

    /**
     * @param Ontology $ontology the only reader of the ontology config
     */
    public function __construct(private readonly Ontology $ontology = new Ontology())
    {
    }

    /**
     * The name without a trailing " (n)" when the label is one Discogs numbers and the mapping gives it a Discogs external id column; any other name is only trimmed.
     */
    public function clean(string $name, string $label, ImportMapping $mapping): string
    {
        $name = trim($name);

        if (! in_array($label, self::NUMBERED_LABELS, true) || ! $this->hasDiscogsId($label, $mapping)) {
            return $name;
        }

        return $this->stripNumber($name);
    }

    /**
     * The name without a trailing " (n)", for names that come straight from the Discogs API where the label is known to be numbered.
     */
    public function stripNumber(string $name): string
    {
        $name = trim($name);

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
