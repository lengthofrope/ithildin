<?php

namespace App\Imports;

/**
 * Converts between the mapping form fields and the mapping array of a preset.
 */
class ImportMappingForm
{
    public const EXTERNAL_IDS = 'external_ids';

    /**
     * Build the mapping array from submitted form fields; blank choices are left out, validation is left to ImportMapping.
     *
     * @param array<string, mixed> $input the request fields: columns and sources by header position, edges, constants and check_labels
     * @param list<string> $headers the headers of the file, by position
     *
     * @return array<string, mixed>
     */
    public function toMapping(array $input, array $headers): array
    {
        return [
            'columns' => $this->columns($input, $headers),
            'edges' => $this->edges($input['edges'] ?? []),
            'constants' => $this->constants($input['constants'] ?? []),
            'check_labels' => array_values(array_filter((array) ($input['check_labels'] ?? []), 'is_string')),
        ];
    }

    /**
     * The validation errors of the submitted fields by field: an external id column without a source, and edge or fixed node rows that are filled in half.
     *
     * @param array<string, mixed> $input the request fields
     * @param list<string> $headers the headers of the file, by position
     *
     * @return array<string, string> messages keyed by `sources.{position}`, `edges.{index}` or `constants.{index}`
     */
    public function errors(array $input, array $headers): array
    {
        $errors = [];

        foreach ((array) ($input['columns'] ?? []) as $position => $target) {
            $isExternal = str_ends_with(trim((string) $target), '.'.self::EXTERNAL_IDS);

            if ($isExternal && isset($headers[$position]) && trim((string) ($input['sources'][$position] ?? '')) === '') {
                $errors["sources.{$position}"] = __('Choose a source for :column.', ['column' => $headers[$position]]);
            }
        }

        foreach ((array) ($input['edges'] ?? []) as $index => $row) {
            if ($this->isHalfFilled($row, ['type', 'from', 'to'], ['type', 'from', 'to'])) {
                $errors["edges.{$index}"] = __('Edge row :row needs a from kind, a relation and a to kind.', ['row' => $index + 1]);
            }
        }

        foreach ((array) ($input['constants'] ?? []) as $index => $row) {
            if ($this->isHalfFilled($row, ['type', 'label', 'fixed_label', 'fixed_name', 'fixed_id'], ['type', 'label', 'fixed_label', 'fixed_name'])) {
                $errors["constants.{$index}"] = __('Fixed node row :row needs a mapped kind, a relation, a fixed kind and a fixed node.', ['row' => $index + 1]);
            }
        }

        return $errors;
    }

    /**
     * The form values of submitted fields, to show them again after a refused submit: every edge and fixed node row keeps its own index,
     * also a half filled one, so the errors keyed `edges.{index}` and `constants.{index}` land on the row they belong to.
     *
     * @param array<string, mixed> $input the request fields
     * @param list<string> $headers the headers of the file, by position
     *
     * @return array{columns: array<string, string>, sources: array<string, string>, edges: array<int, array<string, string>>, constants: array<int, array<string, string>>, check_labels: list<string>}
     */
    public function fromInput(array $input, array $headers): array
    {
        $form = $this->toForm($this->toMapping($input, $headers));
        $form['edges'] = $this->inputRows($input['edges'] ?? [], ['type' => '', 'from' => '', 'to' => '']);
        $form['constants'] = $this->inputRows($input['constants'] ?? [], ['type' => '', 'label' => '', 'direction' => 'out', 'fixed_label' => '', 'fixed_name' => '', 'fixed_id' => '']);

        return $form;
    }

    /**
     * The form values of a stored mapping: the choice and external source per header, the edge and constant rows and the checked labels.
     *
     * @param array<string, mixed>|null $mapping
     *
     * @return array{columns: array<string, string>, sources: array<string, string>, edges: list<array<string, string>>, constants: list<array<string, string>>, check_labels: list<string>}
     */
    public function toForm(?array $mapping): array
    {
        $columns = [];
        $sources = [];

        foreach ((array) ($mapping['columns'] ?? []) as $header => $target) {
            $parts = explode('.', (string) $target, 3);
            $columns[$header] = $parts[0].'.'.($parts[1] ?? '');
            $sources[$header] = $parts[2] ?? '';
        }

        return [
            'columns' => $columns,
            'sources' => $sources,
            'edges' => array_values((array) ($mapping['edges'] ?? [])),
            'constants' => array_map($this->constantRow(...), array_values((array) ($mapping['constants'] ?? []))),
            'check_labels' => array_values((array) ($mapping['check_labels'] ?? [])),
        ];
    }

    /**
     * The submitted rows by their own index with every field as a string, defaults for the missing ones.
     *
     * @param array<string, string> $defaults the fields of a row with their blank values
     *
     * @return array<int, array<string, string>>
     */
    private function inputRows(mixed $rows, array $defaults): array
    {
        $values = [];

        foreach ((array) $rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            foreach ($defaults as $field => $default) {
                $values[$index][$field] = is_scalar($row[$field] ?? null) ? (string) $row[$field] : $default;
            }
        }

        return $values;
    }

    /**
     * Whether a row has some of its fields filled but not all required ones; a row without any value is empty and ignored.
     *
     * @param list<string> $fields every field that counts as filled in
     * @param list<string> $required the fields that must be filled when any is
     */
    private function isHalfFilled(mixed $row, array $fields, array $required): bool
    {
        if (! is_array($row)) {
            return false;
        }

        $filled = fn (string $field): bool => trim((string) ($row[$field] ?? '')) !== '';

        return array_filter($fields, $filled) !== [] && array_filter($required, $filled) !== $required;
    }

    /**
     * Map every chosen header to its target; an external id target gets its source appended.
     *
     * @param array<string, mixed> $input
     * @param list<string> $headers
     *
     * @return array<string, string>
     */
    private function columns(array $input, array $headers): array
    {
        $columns = [];

        foreach ((array) ($input['columns'] ?? []) as $position => $target) {
            $target = trim((string) $target);

            if ($target === '' || ! isset($headers[$position])) {
                continue;
            }

            if (str_ends_with($target, '.'.self::EXTERNAL_IDS)) {
                $target .= '.'.trim((string) ($input['sources'][$position] ?? ''));
            }

            $columns[$headers[$position]] = $target;
        }

        return $columns;
    }

    /**
     * Keep the edge rows that name a type.
     *
     * @param mixed $rows
     *
     * @return list<array{type: string, from: string, to: string}>
     */
    private function edges(mixed $rows): array
    {
        $edges = [];

        foreach ((array) $rows as $row) {
            if (is_array($row) && trim((string) ($row['type'] ?? '')) !== '') {
                $edges[] = ['type' => (string) $row['type'], 'from' => (string) ($row['from'] ?? ''), 'to' => (string) ($row['to'] ?? '')];
            }
        }

        return $edges;
    }

    /**
     * Turn the constant rows into edges between a mapped label and a fixed named node, in the chosen direction.
     *
     * @param mixed $rows
     *
     * @return list<array<string, mixed>>
     */
    private function constants(mixed $rows): array
    {
        $constants = [];

        foreach ((array) $rows as $row) {
            if (! is_array($row) || trim((string) ($row['type'] ?? '')) === '') {
                continue;
            }

            $mapped = (string) ($row['label'] ?? '');
            $fixed = ['label' => (string) ($row['fixed_label'] ?? ''), 'name' => (string) ($row['fixed_name'] ?? '')];

            if (trim((string) ($row['fixed_id'] ?? '')) !== '') {
                $fixed = ['label' => $fixed['label'], 'id' => trim((string) $row['fixed_id']), 'name' => $fixed['name']];
            }

            $inbound = ($row['direction'] ?? 'out') === 'in';

            $constants[] = ['type' => (string) $row['type'], 'from' => $inbound ? $fixed : $mapped, 'to' => $inbound ? $mapped : $fixed];
        }

        return $constants;
    }

    /**
     * The form row of a stored constant edge.
     *
     * @param array{type: string, from: string|array<string, string>, to: string|array<string, string>} $constant
     *
     * @return array{type: string, label: string, direction: string, fixed_label: string, fixed_name: string, fixed_id: string}
     */
    private function constantRow(array $constant): array
    {
        $inbound = is_array($constant['from']);
        $fixed = $inbound ? $constant['from'] : $constant['to'];

        return [
            'type' => $constant['type'],
            'label' => $inbound ? (string) $constant['to'] : (string) $constant['from'],
            'direction' => $inbound ? 'in' : 'out',
            'fixed_label' => $fixed['label'],
            'fixed_name' => $fixed['name'],
            'fixed_id' => $fixed['id'] ?? '',
        ];
    }
}
