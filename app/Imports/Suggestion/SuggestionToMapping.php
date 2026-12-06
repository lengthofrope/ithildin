<?php

namespace App\Imports\Suggestion;

use App\Graph\Ontology;
use App\Graph\UnknownOntologyType;
use App\Imports\ImportBatchOwner;
use App\Imports\ImportMapping;
use App\Imports\InvalidImportMapping;
use App\Models\ImportBatch;

/**
 * Turns a schema-valid mapping suggestion reply into the stored suggestion: the preset-shaped mapping the one mapping validation accepts, the reasons per mapped header and the owner.
 */
class SuggestionToMapping
{
    /**
     * @param Ontology $ontology the only reader of the ontology config
     */
    public function __construct(private readonly Ontology $ontology)
    {
    }

    /**
     * The stored suggestion for the batch: description, mapping, reasons per header, the indexes of fixed nodes by name, the dropped parts, the owner and no preset.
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
        $columns = [];
        $reasons = [];

        foreach ($reply['columns'] as $column) {
            if ($column['target'] === 'skip') {
                continue;
            }

            $source = $column['source'] ?? null;
            $columns[$column['header']] = $column['target'].($source === null ? '' : '.'.$source);
            $reasons[$column['header']] = $column['reason'];
        }

        $constants = [];

        foreach ($reply['fixed'] as $fixed) {
            $node = ['label' => $fixed['label'], 'id' => $fixed['id'], 'name' => $fixed['name']];
            $constants[] = $fixed['direction'] === 'out'
                ? ['type' => $fixed['type'], 'from' => $fixed['mapped'], 'to' => $node]
                : ['type' => $fixed['type'], 'from' => $node, 'to' => $fixed['mapped']];
        }

        $mapping = ImportMapping::fromArray(['columns' => $columns, 'edges' => $reply['edges'], 'constants' => $constants], $this->ontology);

        return [
            'description' => $reply['description'],
            'mapping' => $mapping->toArray(),
            'reasons' => $reasons,
            'new_fixed' => [],
            'dropped' => [],
            'owner' => $this->owner($reply['owner'], $person, $mapping->labels()),
            'preset_id' => null,
        ];
    }

    /**
     * The owner of the rows: the linked person, the relation and the first mapped label the relation may point to from a person.
     *
     * @param array{relation: string}|null $owner
     * @param array{id: string, label: string, name: string}|null $person
     * @param list<string> $labels
     * @return array{node_id: string, relation: string, label: string}|null
     */
    private function owner(?array $owner, ?array $person, array $labels): ?array
    {
        if ($owner === null || $person === null) {
            return null;
        }

        $relation = $this->ontology->canonicalRelationship($owner['relation']);
        $allowed = $this->ontology->endpoints($relation);

        foreach ($labels as $label) {
            if (in_array(ImportBatchOwner::PERSON, $allowed['from'], true) && in_array($label, $allowed['to'], true)) {
                return ['node_id' => $person['id'], 'relation' => $relation, 'label' => $label];
            }
        }

        return null;
    }
}
