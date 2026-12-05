<?php

namespace App\Graph;

/**
 * The only reader of the ontology config: labels, relationship types, synonyms and their rules.
 */
class Ontology
{
    /**
     * Return every label name.
     *
     * @return list<string>
     */
    public function labels(): array
    {
        return array_keys($this->config('labels'));
    }

    /**
     * Return every canonical relationship type.
     *
     * @return list<string>
     */
    public function relationshipTypes(): array
    {
        return array_keys($this->config('relationships'));
    }

    /**
     * Return the property that names nodes of the label.
     */
    public function namingProperty(string $label): string
    {
        $this->assertLabel($label);

        return $this->config('labels')[$label]['naming_property'];
    }

    /**
     * Return the properties the label allows.
     *
     * @return list<string>
     */
    public function properties(string $label): array
    {
        $this->assertLabel($label);

        return $this->config('labels')[$label]['properties'];
    }

    /**
     * Resolve a relationship type or synonym, case-insensitively, to its canonical type.
     *
     * @throws UnknownOntologyType
     */
    public function canonicalRelationship(string $type): string
    {
        $upper = strtoupper($type);
        $upperSynonyms = array_change_key_case($this->config('synonyms'), CASE_UPPER);
        $canonical = $upperSynonyms[$upper] ?? $upper;

        if (! array_key_exists($canonical, $this->config('relationships'))) {
            throw UnknownOntologyType::relationship($type);
        }

        return $canonical;
    }

    /**
     * Return the labels a relationship type, or the canonical type of a synonym, may start and end at.
     *
     * @return array{from: list<string>, to: list<string>}
     *
     * @throws UnknownOntologyType
     */
    public function endpoints(string $type): array
    {
        $rule = $this->config('relationships')[$this->canonicalRelationship($type)];

        return ['from' => $rule['from'], 'to' => $rule['to']];
    }

    /**
     * Whether a relationship type, or the canonical type of a synonym, holds one open fact per start node at a time, so a new fact with another target closes the old one.
     *
     * @throws UnknownOntologyType
     */
    public function isSingle(string $type): bool
    {
        return (bool) ($this->config('relationships')[$this->canonicalRelationship($type)]['single'] ?? false);
    }

    /**
     * Whether a relationship type, or the canonical type of a synonym, holds the same fact in both directions, so an edge from A to B equals one from B to A.
     *
     * @throws UnknownOntologyType
     */
    public function isSymmetric(string $type): bool
    {
        return (bool) ($this->config('relationships')[$this->canonicalRelationship($type)]['symmetric'] ?? false);
    }

    /**
     * Throw when the label is not part of the ontology.
     *
     * @throws UnknownOntologyType
     */
    public function assertLabel(string $label): void
    {
        if (! array_key_exists($label, $this->config('labels'))) {
            throw UnknownOntologyType::label($label);
        }
    }

    /**
     * Throw when a property name is not allowed on the label.
     *
     * @param array<string, mixed> $properties
     *
     * @throws UnknownOntologyType
     */
    public function assertProperties(string $label, array $properties): void
    {
        $allowed = $this->properties($label);

        foreach (array_keys($properties) as $property) {
            if (! in_array($property, $allowed, true)) {
                throw UnknownOntologyType::property($label, (string) $property);
            }
        }
    }

    /**
     * Validate a relationship between two labels and return its canonical type.
     *
     * @throws UnknownOntologyType
     */
    public function assertRelationship(string $type, string $startLabel, string $endLabel): string
    {
        $canonical = $this->canonicalRelationship($type);
        $rule = $this->config('relationships')[$canonical];

        if (! in_array($startLabel, $rule['from'], true) || ! in_array($endLabel, $rule['to'], true)) {
            throw UnknownOntologyType::endpoints($canonical, $startLabel, $endLabel);
        }

        return $canonical;
    }

    /**
     * Read one section of the ontology config.
     *
     * @return array<string, mixed>
     */
    private function config(string $section): array
    {
        return config("ontology.{$section}", []);
    }
}
