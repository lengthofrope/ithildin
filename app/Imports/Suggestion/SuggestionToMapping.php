<?php

namespace App\Imports\Suggestion;

use App\Enrichment\EnrichmentSource;
use App\Extraction\ExtractableTypes;
use App\Graph\Ontology;
use App\Graph\UnknownOntologyType;
use App\Imports\FixedNodes;
use App\Imports\ImportBatchOwner;
use App\Imports\ImportMapping;
use App\Imports\InvalidImportMapping;
use App\Models\ImportBatch;

/**
 * Turns a schema-valid mapping suggestion reply into the stored suggestion: every part the ontology, the file or the uploader's view of the graph does not allow is dropped with a reason, and the rest becomes the preset-shaped mapping the one mapping validation accepts.
 */
class SuggestionToMapping
{
    private const EXTERNAL_IDS = 'external_ids';

    /** @var list<array{part: string, reason: string}> */
    private array $dropped = [];

    /**
     * @param Ontology $ontology the only reader of the ontology config
     * @param ExtractableTypes $types the entity labels and relationship types a suggestion may use
     * @param FixedNodes $fixedNodes resolves a fixed node picked by id as a visible node of the batch's realm
     */
    public function __construct(
        private readonly Ontology $ontology,
        private readonly ExtractableTypes $types,
        private readonly FixedNodes $fixedNodes,
    ) {
    }

    /**
     * The stored suggestion for the batch: description, mapping, reasons per mapped header, the indexes of the constants whose fixed node is new, the dropped parts, the owner and no preset.
     *
     * @param array<string, mixed> $reply a reply that passed MappingSuggestionSchema
     * @param list<string> $headers the headers of the batch's file
     * @param array{id: string, label: string, name: string}|null $person the uploader's linked person, when visible
     * @return array{description: string, mapping: array<string, mixed>, reasons: array<string, string>, new_fixed: list<int>, dropped: list<array{part: string, reason: string}>, owner: array{node_id: string, relation: string, label: string}|null, preset_id: null}
     *
     * @throws InvalidImportMapping when what is left does not form a valid mapping
     * @throws UnknownOntologyType when what is left names a type the ontology does not know
     */
    public function convert(ImportBatch $batch, array $reply, array $headers, ?array $person): array
    {
        $this->dropped = [];
        $columns = $this->columns($reply['columns'], $headers);
        $edges = $this->edges($reply['edges'], $this->labels($columns));
        [$constants, $newFixed] = $this->constants($batch, $reply['fixed'], $this->labels($columns));
        $columns = $this->connected($columns, $edges, $constants);
        $owner = $this->owner($reply['owner'], $person, $this->labels($columns));

        $mapping = ImportMapping::fromArray([
            'columns' => array_map(fn (array $column): string => $column['target'], $columns),
            'edges' => $edges,
            'constants' => $constants,
        ], $this->ontology);

        return [
            'description' => $reply['description'],
            'mapping' => $mapping->toArray(),
            'reasons' => array_map(fn (array $column): string => $column['reason'], $columns),
            'new_fixed' => $newFixed,
            'dropped' => $this->dropped,
            'owner' => $owner,
            'preset_id' => null,
        ];
    }

    /**
     * The mapped columns keyed by header, each with its full target, label and reason; skipped columns are left out, and columns of a label without its naming column are dropped.
     *
     * @param list<array<string, mixed>> $replyColumns
     * @param list<string> $headers
     * @return array<string, array{target: string, label: string, property: string, reason: string}>
     */
    private function columns(array $replyColumns, array $headers): array
    {
        $columns = [];
        $targets = [];

        foreach ($replyColumns as $column) {
            if ($column['target'] === 'skip') {
                continue;
            }

            $header = $column['header'];
            [$label, $property] = explode('.', $column['target'], 2);
            $source = trim((string) ($column['source'] ?? ''));
            $source = $source === '' ? null : $source;
            $target = $source === null ? $column['target'] : "{$column['target']}.{$source}";
            $reason = match (true) {
                ! in_array($header, $headers, true) => "The file has no header \"{$header}\".",
                isset($columns[$header]) => "Column {$header} is already mapped.",
                default => $this->targetProblem($label, $property, $source) ?? (isset($targets[$target]) ? "{$target} is already mapped from column {$targets[$target]}." : null),
            };

            if ($reason !== null) {
                $this->drop("Column {$header}", $reason);

                continue;
            }

            $targets[$target] = $header;
            $columns[$header] = ['target' => $target, 'label' => $label, 'property' => $property, 'reason' => $column['reason']];
        }

        return $this->named($columns);
    }

    /**
     * Why a column target cannot be used, or null when the label, property and source are known.
     */
    private function targetProblem(string $label, string $property, ?string $source): ?string
    {
        if (! $this->types->allowsLabel($label)) {
            return "Unknown label \"{$label}\".";
        }

        if (! in_array($property, $this->ontology->properties($label), true)) {
            return "{$label} has no property \"{$property}\".";
        }

        if ($property !== self::EXTERNAL_IDS) {
            return $source === null ? null : 'Only an external id column takes a source.';
        }

        if ($source === null) {
            return 'An external id column needs a source.';
        }

        return EnrichmentSource::tryFrom($source) === null ? "Unknown external id source \"{$source}\"." : null;
    }

    /**
     * The columns without those of a label that has no column for its naming property.
     *
     * @param array<string, array{target: string, label: string, property: string, reason: string}> $columns
     * @return array<string, array{target: string, label: string, property: string, reason: string}>
     */
    private function named(array $columns): array
    {
        foreach ($this->labels($columns) as $label) {
            $naming = $this->ontology->namingProperty($label);
            $named = array_filter($columns, fn (array $column): bool => $column['label'] === $label && $column['property'] === $naming);

            if ($named === []) {
                $columns = $this->dropLabel($columns, $label, "{$label} has no column for its {$naming}.");
            }
        }

        return $columns;
    }

    /**
     * The edges between mapped labels that the ontology allows, with canonical types.
     *
     * @param list<array{type: string, from: string, to: string}> $replyEdges
     * @param list<string> $labels
     * @return list<array{type: string, from: string, to: string}>
     */
    private function edges(array $replyEdges, array $labels): array
    {
        $edges = [];

        foreach ($replyEdges as $edge) {
            $reason = $this->unmapped([$edge['from'], $edge['to']], $labels) ?? $this->relationshipProblem($edge['type'], $edge['from'], $edge['to']);

            if ($reason !== null) {
                $this->drop("Edge {$edge['from']} {$edge['type']} {$edge['to']}", $reason);

                continue;
            }

            $edges[] = ['type' => $this->ontology->canonicalRelationship($edge['type']), 'from' => $edge['from'], 'to' => $edge['to']];
        }

        return $edges;
    }

    /**
     * The constant edges of the fixed nodes the ontology and the uploader's view allow, and the indexes of those whose node is new (picked by name).
     *
     * @param list<array<string, mixed>> $replyFixed
     * @param list<string> $labels
     * @return array{0: list<array<string, mixed>>, 1: list<int>}
     */
    private function constants(ImportBatch $batch, array $replyFixed, array $labels): array
    {
        $constants = [];
        $newFixed = [];

        foreach ($replyFixed as $fixed) {
            [$from, $to] = $fixed['direction'] === 'out' ? [$fixed['mapped'], $fixed['label']] : [$fixed['label'], $fixed['mapped']];
            $reason = ($this->types->allowsLabel($fixed['label']) ? null : "Unknown label \"{$fixed['label']}\".")
                ?? $this->unmapped([$fixed['mapped']], $labels)
                ?? $this->relationshipProblem($fixed['type'], $from, $to);
            $node = $reason === null ? $this->fixedNode($batch, $fixed, $reason) : null;

            if ($node === null) {
                $this->drop("Fixed {$fixed['label']} {$fixed['name']}", $reason);

                continue;
            }

            if (! isset($node['id'])) {
                $newFixed[] = count($constants);
            }

            $type = $this->ontology->canonicalRelationship($fixed['type']);
            $constants[] = $fixed['direction'] === 'out'
                ? ['type' => $type, 'from' => $fixed['mapped'], 'to' => $node]
                : ['type' => $type, 'from' => $node, 'to' => $fixed['mapped']];
        }

        return [$constants, $newFixed];
    }

    /**
     * The fixed node by name, or by id with the node's current name when it is a visible node of that label; null with the reason set when it is not, or when the name is blank.
     *
     * @param array<string, mixed> $fixed
     * @return array{label: string, name: string, id?: string}|null
     */
    private function fixedNode(ImportBatch $batch, array $fixed, ?string &$reason): ?array
    {
        $id = trim((string) ($fixed['id'] ?? ''));

        try {
            $name = trim($id === '' ? $fixed['name'] : $this->fixedNodes->name($batch, $fixed['label'], $id));
        } catch (InvalidImportMapping $invisible) {
            $reason = $invisible->getMessage();

            return null;
        }

        if ($name === '') {
            $reason = "The fixed {$fixed['label']} node needs a name.";

            return null;
        }

        return $id === '' ? ['label' => $fixed['label'], 'name' => $name] : ['label' => $fixed['label'], 'id' => $id, 'name' => $name];
    }

    /**
     * The columns without those of labels that no edge or constant connects.
     *
     * @param array<string, array{target: string, label: string, property: string, reason: string}> $columns
     * @param list<array{type: string, from: string, to: string}> $edges
     * @param list<array<string, mixed>> $constants
     * @return array<string, array{target: string, label: string, property: string, reason: string}>
     */
    private function connected(array $columns, array $edges, array $constants): array
    {
        $ends = [];

        foreach ([...$edges, ...$constants] as $edge) {
            array_push($ends, $edge['from'], $edge['to']);
        }

        foreach ($this->labels($columns) as $label) {
            if (! in_array($label, $ends, true)) {
                $columns = $this->dropLabel($columns, $label, "{$label} is not connected by any edge.");
            }
        }

        return $columns;
    }

    /**
     * The owner of the rows: the linked person, the canonical relation and the first mapped label the relation may point to from a person; dropped with a reason when that is not possible.
     *
     * @param array{relation: string}|null $owner
     * @param array{id: string, label: string, name: string}|null $person
     * @param list<string> $labels
     * @return array{node_id: string, relation: string, label: string}|null
     */
    private function owner(?array $owner, ?array $person, array $labels): ?array
    {
        if ($owner === null) {
            return null;
        }

        if ($person === null) {
            return $this->drop('Owner', 'You have no linked person in this realm.');
        }

        if (! $this->knownRelationship($owner['relation'])) {
            return $this->drop('Owner', "Unknown relationship type \"{$owner['relation']}\".");
        }

        $relation = $this->ontology->canonicalRelationship($owner['relation']);
        $allowed = $this->ontology->endpoints($relation);

        foreach ($labels as $label) {
            if (in_array(ImportBatchOwner::PERSON, $allowed['from'], true) && in_array($label, $allowed['to'], true)) {
                return ['node_id' => $person['id'], 'relation' => $relation, 'label' => $label];
            }
        }

        return $this->drop('Owner', "{$relation} does not run from Person to a mapped label.");
    }

    /**
     * Why a relationship between the labels cannot be used, or null when the ontology allows it.
     */
    private function relationshipProblem(string $type, string $from, string $to): ?string
    {
        if (! $this->knownRelationship($type)) {
            return "Unknown relationship type \"{$type}\".";
        }

        $canonical = $this->ontology->canonicalRelationship($type);
        $endpoints = $this->ontology->endpoints($canonical);

        return in_array($from, $endpoints['from'], true) && in_array($to, $endpoints['to'], true)
            ? null
            : "{$canonical} does not run from {$from} to {$to}.";
    }

    /**
     * Whether the type, or the synonym of one, is a relationship type a suggestion may use.
     */
    private function knownRelationship(string $type): bool
    {
        try {
            return $this->types->allowsRelationship($this->ontology->canonicalRelationship($type));
        } catch (UnknownOntologyType) {
            return false;
        }
    }

    /**
     * The reason for the first of the labels that is not mapped, or null when all are.
     *
     * @param list<string> $ends
     * @param list<string> $labels
     */
    private function unmapped(array $ends, array $labels): ?string
    {
        foreach ($ends as $end) {
            if (! in_array($end, $labels, true)) {
                return "{$end} is not a mapped label.";
            }
        }

        return null;
    }

    /**
     * The mapped labels of the columns, in column order.
     *
     * @param array<string, array{target: string, label: string, property: string, reason: string}> $columns
     * @return list<string>
     */
    private function labels(array $columns): array
    {
        return array_values(array_unique(array_column($columns, 'label')));
    }

    /**
     * The columns without those of the label, each dropped with the reason.
     *
     * @param array<string, array{target: string, label: string, property: string, reason: string}> $columns
     * @return array<string, array{target: string, label: string, property: string, reason: string}>
     */
    private function dropLabel(array $columns, string $label, string $reason): array
    {
        foreach ($columns as $header => $column) {
            if ($column['label'] === $label) {
                $this->drop("Column {$header}", $reason);
                unset($columns[$header]);
            }
        }

        return $columns;
    }

    /**
     * Record a dropped part with its reason; null, for the callers that drop instead of returning a value.
     */
    private function drop(string $part, string $reason): null
    {
        $this->dropped[] = ['part' => $part, 'reason' => $reason];

        return null;
    }
}
