<?php

namespace App\Extraction;

use App\Graph\Ontology;
use App\Graph\UnknownOntologyType;

/**
 * Turns a schema-valid extraction response into items inside the ontology: synonyms become canonical types, items outside the ontology are dropped into the report, and items that use a proposed new type wait for it.
 */
class ExtractionParser
{
    /**
     * @param Ontology $ontology the only reader of the ontology config
     * @param ExtractableTypes $types the labels and relationship types an extraction may propose
     */
    public function __construct(private readonly Ontology $ontology, private readonly ExtractableTypes $types)
    {
    }

    /**
     * Parse the response against the candidates that were offered to the model; a node that names a candidate of an ambiguous relational phrase gets every candidate of that phrase as options and no suggested match.
     *
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, new_types: list<array<string, mixed>>} $response
     * @param list<array{id: string, label: string, name: string, phrase?: string|null, ambiguous?: bool}> $candidates
     */
    public function parse(array $response, array $candidates): ParsedExtraction
    {
        $run = new ParserRun();

        foreach ($response['new_types'] as $newType) {
            $this->newType($run, $newType);
        }

        $candidatesById = array_column($candidates, null, 'id');
        $options = $this->ambiguousOptions($candidates);

        foreach ($response['nodes'] as $node) {
            $this->node($run, $node, $candidatesById, $options);
        }

        foreach ($response['edges'] as $edge) {
            $this->edge($run, $edge);
        }

        return new ParsedExtraction($run->items, $run->dropped, array_values($run->newTypes));
    }

    /**
     * The canonical label name: words joined in PascalCase.
     */
    public function canonicalLabel(string $name): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $name, flags: PREG_SPLIT_NO_EMPTY);

        return implode('', array_map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)).mb_substr($word, 1), $words));
    }

    /**
     * The canonical relationship type name: words joined in UPPER_SNAKE_CASE.
     */
    public function canonicalRelationshipName(string $name): string
    {
        return implode('_', preg_split('/[^\p{L}\p{N}]+/u', mb_strtoupper($name), flags: PREG_SPLIT_NO_EMPTY));
    }

    /**
     * Accept a proposed new type under its canonical name unless the ontology already has it or the name is unusable.
     *
     * @param array{kind: string, name: string, description: string} $newType
     */
    private function newType(ParserRun $run, array $newType): void
    {
        $isLabel = $newType['kind'] === 'label';
        $name = $isLabel ? $this->canonicalLabel($newType['name']) : $this->canonicalRelationshipName($newType['name']);
        $kindName = $isLabel ? 'Label' : 'Relationship type';

        if (preg_match('/^\p{L}/u', $name) !== 1) {
            $run->drop('new_type', $newType['name'], "{$kindName} \"{$newType['name']}\" has no usable name.", $newType);

            return;
        }

        $existing = $isLabel ? $this->existingLabel($name) : $this->existingRelationship($name);

        if ($existing !== null) {
            $run->drop('new_type', $name, "{$kindName} {$name} already exists.", $newType);

            return;
        }

        $run->newTypes[$newType['kind'].':'.$name] = ['kind' => $newType['kind'], 'name' => $name, 'description' => $newType['description']];
    }

    /**
     * Keep a node with a known label or a proposed new label, checking its candidate and properties.
     *
     * @param array{key: string, id?: string|null, label: string, properties: array<string, mixed>, confidence?: float|int} $node
     * @param array<string, array{id: string, label: string, name: string}> $candidates
     * @param array<string, list<array{id: string, label: string, name: string}>> $options the options of an ambiguous phrase, keyed by each of its candidate ids
     */
    private function node(ParserRun $run, array $node, array $candidates, array $options): void
    {
        $key = $node['key'];
        $label = $this->existingLabel($this->canonicalLabel($node['label'])) ?? $node['label'];
        $waiting = ! $this->types->allowsLabel($label) && isset($run->newTypes['label:'.$this->canonicalLabel($label)]);
        $label = $waiting ? $this->canonicalLabel($label) : $label;
        $id = $node['id'] ?? null;

        $reason = match (true) {
            $run->hasKey($key) => "Repeated key \"{$key}\".",
            ! $waiting && ! $this->types->allowsLabel($label) => "Unknown label \"{$label}\".",
            $id !== null && ! isset($candidates[$id]) => "Unknown candidate id \"{$id}\".",
            $id !== null && $candidates[$id]['label'] !== $label => "Label {$label} does not match candidate {$id} ({$candidates[$id]['label']}).",
            default => null,
        };

        if ($reason === null && ! $waiting) {
            $naming = $this->ontology->namingProperty($label);
            $name = $node['properties'][$naming] ?? null;
            $reason = is_string($name) && trim($name) !== '' ? null : "Missing the naming property \"{$naming}\" of {$label}.";
        }

        if ($reason !== null) {
            $run->drop('node', $key, $reason, $node);

            return;
        }

        $properties = $waiting ? $node['properties'] : $this->allowedProperties($run, $key, $label, $node['properties']);
        $run->nodeLabels[$key] = ['label' => $label, 'waiting' => $waiting];
        $ambiguous = $id === null ? null : ($options[$id] ?? null);
        $suggested = $id === null || $ambiguous !== null ? null : $this->match($candidates[$id]);
        $run->keep('node', $key, ['label' => $label, 'properties' => $properties], $suggested, isset($node['confidence']) ? (float) $node['confidence'] : null, $waiting, $ambiguous);
    }

    /**
     * The candidates of each ambiguous relational phrase as id, label and name, keyed by every candidate id of that phrase.
     *
     * @param list<array{id: string, label: string, name: string, phrase?: string|null, ambiguous?: bool}> $candidates
     * @return array<string, list<array{id: string, label: string, name: string}>>
     */
    private function ambiguousOptions(array $candidates): array
    {
        $phrases = [];

        foreach ($candidates as $candidate) {
            if (($candidate['ambiguous'] ?? false) && isset($candidate['phrase'])) {
                $phrases[$candidate['phrase']][] = $this->match($candidate);
            }
        }

        $options = [];

        foreach ($phrases as $group) {
            foreach ($group as $candidate) {
                $options[$candidate['id']] = $group;
            }
        }

        return $options;
    }

    /**
     * The candidate as the id, label and name a stored match keeps.
     *
     * @param array{id: string, label: string, name: string} $candidate
     * @return array{id: string, label: string, name: string}
     */
    private function match(array $candidate): array
    {
        return ['id' => $candidate['id'], 'label' => $candidate['label'], 'name' => $candidate['name']];
    }

    /**
     * Keep an edge between kept nodes with a known type or a proposed new type, checking its endpoints against the ontology.
     *
     * @param array{from: string, type: string, to: string, valid_from?: string|null, ended?: bool, valid_to?: string|null, confidence: float|int} $edge
     */
    private function edge(ParserRun $run, array $edge): void
    {
        $type = $this->existingRelationship($edge['type']) ?? $this->canonicalRelationshipName($edge['type']);
        $key = "{$edge['from']}-{$type}->{$edge['to']}";
        $from = $run->nodeLabels[$edge['from']] ?? null;
        $to = $run->nodeLabels[$edge['to']] ?? null;
        $newType = isset($run->newTypes['relationship:'.$type]);
        $known = $this->existingRelationship($edge['type']) !== null;
        $waiting = $newType || ($from['waiting'] ?? false) || ($to['waiting'] ?? false);

        $reason = match (true) {
            $from === null => "Endpoint \"{$edge['from']}\" was dropped or does not exist.",
            $to === null => "Endpoint \"{$edge['to']}\" was dropped or does not exist.",
            ! $known && ! $newType => "Unknown relationship type \"{$edge['type']}\".",
            $known && ! $this->types->allowsRelationship($type) => "Relationship type {$type} cannot be proposed by extraction.",
            ! ExtractionSchema::isValidFrom($edge['valid_from'] ?? null) => "Invalid valid_from \"{$edge['valid_from']}\".",
            ! ExtractionSchema::isValidFrom($edge['valid_to'] ?? null) => "Invalid valid_to \"{$edge['valid_to']}\".",
            ! ExtractionSchema::endsAfterStart($edge['valid_from'] ?? null, $edge['valid_to'] ?? null) => "valid_to \"{$edge['valid_to']}\" does not lie after valid_from \"{$edge['valid_from']}\".",
            $run->hasKey($key) => "Repeated key \"{$key}\".",
            default => null,
        };

        if ($reason === null && ! $waiting && ! $this->endpointsAllowed($type, $from['label'], $to['label'])) {
            $reason = "{$type} may not connect {$from['label']} to {$to['label']}.";
        }

        if ($reason !== null) {
            $run->drop('edge', $key, $reason, $edge);

            return;
        }

        $run->keep('edge', $key, $this->edgeProposal($edge, $type), null, (float) $edge['confidence'], $waiting);
    }

    /**
     * The proposal of a kept edge; `ended` and `valid_to` are only present when the edge ended or has an end, so proposals without them keep their earlier form.
     *
     * @param array{from: string, type: string, to: string, valid_from?: string|null, ended?: bool, valid_to?: string|null} $edge
     * @return array{from: string, type: string, to: string, valid_from: string|null, ended?: true, valid_to?: string}
     */
    private function edgeProposal(array $edge, string $type): array
    {
        $proposal = ['from' => $edge['from'], 'type' => $type, 'to' => $edge['to'], 'valid_from' => $edge['valid_from'] ?? null];

        if ($edge['ended'] ?? false) {
            $proposal['ended'] = true;
        }

        if (($edge['valid_to'] ?? null) !== null) {
            $proposal['valid_to'] = $edge['valid_to'];
        }

        return $proposal;
    }

    /**
     * The properties the label allows; every other property is dropped into the report.
     *
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    private function allowedProperties(ParserRun $run, string $key, string $label, array $properties): array
    {
        if (! $this->types->allowsLabel($label)) {
            return $properties;
        }

        $allowed = $this->ontology->properties($label);

        foreach (array_diff(array_keys($properties), $allowed) as $property) {
            $run->drop('property', $key, "{$label} does not allow property \"{$property}\".", [$property => $properties[$property]]);
            unset($properties[$property]);
        }

        return $properties;
    }

    /**
     * Whether the ontology lets the relationship type connect the two labels.
     */
    private function endpointsAllowed(string $type, string $fromLabel, string $toLabel): bool
    {
        try {
            $this->ontology->assertRelationship($type, $fromLabel, $toLabel);

            return true;
        } catch (UnknownOntologyType) {
            return false;
        }
    }

    /**
     * The ontology's spelling of a label with the same canonical name, or null.
     */
    private function existingLabel(string $name): ?string
    {
        foreach ($this->ontology->labels() as $label) {
            if ($this->canonicalLabel($label) === $name) {
                return $label;
            }
        }

        return null;
    }

    /**
     * The canonical type of a relationship type or synonym, or null when the ontology does not know it.
     */
    private function existingRelationship(string $type): ?string
    {
        try {
            return $this->ontology->canonicalRelationship($this->canonicalRelationshipName($type));
        } catch (UnknownOntologyType) {
            return null;
        }
    }
}
