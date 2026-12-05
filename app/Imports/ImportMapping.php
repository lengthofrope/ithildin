<?php

namespace App\Imports;

use App\Graph\Ontology;

/**
 * A validated mapping of file columns to ontology properties, with the edges between the mapped labels.
 */
class ImportMapping
{
    /**
     * @param array<string, array{label: string, property: string, source: ?string}> $targets the target of every used column
     * @param list<array{type: string, from: string, to: string}> $edges edges between mapped labels
     * @param list<array{type: string, from: string|array{label: string, name: string, id?: string}, to: string|array{label: string, name: string, id?: string}}> $constants edges to or from fixed named nodes
     * @param list<string> $checkLabels labels whose new entities are checked by hand
     */
    private function __construct(
        private readonly array $targets,
        private readonly array $edges,
        private readonly array $constants,
        private readonly array $checkLabels,
    ) {
    }

    /**
     * Validate the mapping array against the ontology and build the mapping.
     *
     * @param array<string, mixed> $data
     *
     * @throws InvalidImportMapping when the mapping is malformed or inconsistent
     * @throws \App\Graph\UnknownOntologyType when a label, property or relationship type is not in the ontology
     */
    public static function fromArray(array $data, ?Ontology $ontology = null): self
    {
        $ontology ??= new Ontology();
        self::assertShape($data);
        $targets = self::parseTargets($data['columns'] ?? [], $ontology);
        $labels = array_values(array_unique(array_column($targets, 'label')));
        self::assertNamingColumns($targets, $labels, $ontology);

        $edges = self::parseEdges($data['edges'] ?? [], $labels, $ontology);
        $constants = self::parseConstants($data['constants'] ?? [], $labels, $ontology);
        self::assertConnected($labels, $edges, $constants);

        $checkLabels = array_values($data['check_labels'] ?? []);

        foreach ($checkLabels as $label) {
            if (! in_array($label, $labels, true)) {
                throw new InvalidImportMapping("Check-by-hand label {$label} is not mapped.");
            }
        }

        return new self($targets, $edges, $constants, $checkLabels);
    }

    /**
     * The mapping as a plain array, as stored in a preset.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $columns = [];

        foreach ($this->targets as $column => $target) {
            $columns[$column] = $target['label'].'.'.$target['property'].($target['source'] === null ? '' : '.'.$target['source']);
        }

        return [
            'columns' => $columns,
            'edges' => $this->edges,
            'constants' => $this->constants,
            'check_labels' => $this->checkLabels,
        ];
    }

    /**
     * The labels that have at least one mapped column.
     *
     * @return list<string>
     */
    public function labels(): array
    {
        return array_values(array_unique(array_column($this->targets, 'label')));
    }

    /**
     * The file columns the mapping reads.
     *
     * @return list<string>
     */
    public function usedColumns(): array
    {
        return array_keys($this->targets);
    }

    /**
     * The target of every used column.
     *
     * @return array<string, array{label: string, property: string, source: ?string}>
     */
    public function targets(): array
    {
        return $this->targets;
    }

    /**
     * The edges between mapped labels, with canonical types.
     *
     * @return list<array{type: string, from: string, to: string}>
     */
    public function edges(): array
    {
        return $this->edges;
    }

    /**
     * The edges to or from fixed named nodes, with canonical types.
     *
     * @return list<array{type: string, from: string|array{label: string, name: string, id?: string}, to: string|array{label: string, name: string, id?: string}}>
     */
    public function constants(): array
    {
        return $this->constants;
    }

    /**
     * The labels whose new entities are checked by hand.
     *
     * @return list<string>
     */
    public function checkLabels(): array
    {
        return $this->checkLabels;
    }

    /**
     * Refuse a mapping array whose parts do not have the documented shape, before any part is read.
     *
     * @param array<string, mixed> $data
     *
     * @throws InvalidImportMapping
     */
    private static function assertShape(array $data): void
    {
        $columns = $data['columns'] ?? [];

        if (! is_array($columns) || array_filter($columns, fn (mixed $target) => ! is_string($target)) !== []) {
            throw new InvalidImportMapping('Columns must map each column name to a label.property target.');
        }

        foreach (['edges', 'constants'] as $part) {
            $list = $data[$part] ?? [];

            if (! is_array($list) || ! array_is_list($list)) {
                throw new InvalidImportMapping("The {$part} must be a list.");
            }

            foreach ($list as $edge) {
                $valid = is_array($edge) && is_string($edge['type'] ?? null)
                    && (is_string($edge['from'] ?? null) || ($part === 'constants' && is_array($edge['from'] ?? null)))
                    && (is_string($edge['to'] ?? null) || ($part === 'constants' && is_array($edge['to'] ?? null)));

                if (! $valid) {
                    throw new InvalidImportMapping("Every entry of the {$part} needs a type, a from and a to.");
                }
            }
        }

        $checkLabels = $data['check_labels'] ?? [];

        if (! is_array($checkLabels) || ! array_is_list($checkLabels) || array_filter($checkLabels, fn (mixed $label) => ! is_string($label)) !== []) {
            throw new InvalidImportMapping('The check-by-hand labels must be a list of labels.');
        }
    }

    /**
     * Parse and validate the column targets.
     *
     * @param array<string, string> $columns
     *
     * @return array<string, array{label: string, property: string, source: ?string}>
     */
    private static function parseTargets(array $columns, Ontology $ontology): array
    {
        if ($columns === []) {
            throw new InvalidImportMapping('Map at least one column.');
        }

        $targets = [];
        $seen = [];

        foreach ($columns as $column => $target) {
            $parts = explode('.', (string) $target);
            $isExternal = count($parts) === 3 && $parts[1] === 'external_ids' && $parts[2] !== '';

            if (! $isExternal && count($parts) !== 2) {
                throw new InvalidImportMapping("Column {$column} has no label.property target: {$target}");
            }

            $ontology->assertLabel($parts[0]);
            $ontology->assertProperties($parts[0], [$parts[1] => true]);

            $key = $parts[0].'.'.implode('.', array_slice($parts, 1));

            if (isset($seen[$key])) {
                throw new InvalidImportMapping("Column {$column} maps to {$key}, which column {$seen[$key]} already maps.");
            }

            $seen[$key] = $column;
            $targets[$column] = ['label' => $parts[0], 'property' => $parts[1], 'source' => $isExternal ? $parts[2] : null];
        }

        return $targets;
    }

    /**
     * Require the naming property of every mapped label to be mapped, as rows are matched and skipped by it.
     *
     * @param array<string, array{label: string, property: string, source: ?string}> $targets
     * @param list<string> $labels
     */
    private static function assertNamingColumns(array $targets, array $labels, Ontology $ontology): void
    {
        foreach ($labels as $label) {
            $naming = $ontology->namingProperty($label);
            $named = array_filter($targets, fn (array $t) => $t['label'] === $label && $t['property'] === $naming);

            if ($named === []) {
                throw new InvalidImportMapping("Label {$label} needs a column for its {$naming}.");
            }
        }
    }

    /**
     * Validate the edges between mapped labels.
     *
     * @param list<array<string, string>> $edges
     * @param list<string> $labels
     *
     * @return list<array{type: string, from: string, to: string}>
     */
    private static function parseEdges(array $edges, array $labels, Ontology $ontology): array
    {
        $result = [];

        foreach ($edges as $edge) {
            foreach (['from', 'to'] as $end) {
                if (! in_array($edge[$end], $labels, true)) {
                    throw new InvalidImportMapping("Edge end {$edge[$end]} is not a mapped label.");
                }
            }

            $type = $ontology->assertRelationship($edge['type'], $edge['from'], $edge['to']);
            $result[] = ['type' => $type, 'from' => $edge['from'], 'to' => $edge['to']];
        }

        return $result;
    }

    /**
     * Validate the edges to or from fixed named nodes.
     *
     * @param list<array<string, mixed>> $constants
     * @param list<string> $labels
     *
     * @return list<array{type: string, from: string|array{label: string, name: string, id?: string}, to: string|array{label: string, name: string, id?: string}}>
     */
    private static function parseConstants(array $constants, array $labels, Ontology $ontology): array
    {
        $result = [];

        foreach ($constants as $constant) {
            $ends = [];

            foreach (['from', 'to'] as $end) {
                $ends[$end] = self::constantEnd($constant[$end], $labels, $ontology);
            }

            if (is_array($ends['from']) && is_array($ends['to'])) {
                throw new InvalidImportMapping('A constant edge needs one mapped label.');
            }

            $labelOf = fn (string|array $end): string => is_array($end) ? $end['label'] : $end;
            $type = $ontology->assertRelationship($constant['type'], $labelOf($ends['from']), $labelOf($ends['to']));
            $result[] = ['type' => $type, 'from' => $ends['from'], 'to' => $ends['to']];
        }

        return $result;
    }

    /**
     * Validate one end of a constant edge: a mapped label or a fixed named node.
     *
     * @param string|array{label?: string, name?: string, id?: string} $end
     * @param list<string> $labels
     *
     * @return string|array{label: string, name: string, id?: string}
     */
    private static function constantEnd(string|array $end, array $labels, Ontology $ontology): string|array
    {
        if (is_string($end)) {
            if (! in_array($end, $labels, true)) {
                throw new InvalidImportMapping("Constant edge end {$end} is not a mapped label.");
            }

            return $end;
        }

        $ontology->assertLabel($end['label'] ?? '');
        $name = trim((string) ($end['name'] ?? ''));

        if ($name === '') {
            throw new InvalidImportMapping("The fixed {$end['label']} node needs a name.");
        }

        $fixed = ['label' => $end['label'], 'name' => $name];
        $id = trim((string) ($end['id'] ?? ''));

        return $id === '' ? $fixed : ['label' => $fixed['label'], 'id' => $id, 'name' => $name];
    }

    /**
     * Require every mapped label to take part in an edge.
     *
     * @param list<string> $labels
     * @param list<array{type: string, from: string, to: string}> $edges
     * @param list<array{type: string, from: string|array<string, string>, to: string|array<string, string>}> $constants
     */
    private static function assertConnected(array $labels, array $edges, array $constants): void
    {
        $connected = [];

        foreach ($edges as $edge) {
            array_push($connected, $edge['from'], $edge['to']);
        }

        foreach ($constants as $constant) {
            foreach (['from', 'to'] as $end) {
                if (is_string($constant[$end])) {
                    $connected[] = $constant[$end];
                }
            }
        }

        foreach ($labels as $label) {
            if (! in_array($label, $connected, true)) {
                throw new InvalidImportMapping("Label {$label} is not connected by any edge.");
            }
        }
    }
}
