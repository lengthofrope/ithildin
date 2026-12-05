<?php

namespace App\Imports;

use App\Graph\Ontology;
use App\Graph\UnknownOntologyType;
use App\Models\ImportBatch;

/**
 * Whose data a batch is: an existing person node, the relation from that person and the mapped kind the relation points to.
 */
final class ImportBatchOwner
{
    public const PERSON = 'Person';

    /**
     * @param string $nodeId the id of the owning person node
     * @param string $relation the relationship type that starts at the person
     * @param string $label the mapped kind the relation points to
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly string $relation,
        public readonly string $label,
    ) {
    }

    /**
     * The owner stored on the batch, or null when the batch has none.
     */
    public static function fromBatch(ImportBatch $batch): ?self
    {
        if (blank($batch->owner_node_id) || blank($batch->owner_relation) || blank($batch->owner_label)) {
            return null;
        }

        return new self($batch->owner_node_id, $batch->owner_relation, $batch->owner_label);
    }

    /**
     * The owner of the submitted form fields, or null when no relation and kind are chosen (a person alone, such as the preselected linked person, is no owner).
     *
     * @param array<string, mixed> $input the request fields `owner_node_id`, `owner_relation` and `owner_label`
     * @param list<string> $mappedLabels the kinds the mapping reads
     *
     * @throws InvalidImportMapping when the choice is half filled or names a kind the mapping does not read
     * @throws UnknownOntologyType when the relation is unknown or not allowed from a person to the kind
     */
    public static function fromInput(array $input, array $mappedLabels, Ontology $ontology): ?self
    {
        $fields = array_map(fn (string $field): string => trim((string) ($input[$field] ?? '')), ['owner_node_id', 'owner_relation', 'owner_label']);

        if (array_filter([$fields[1], $fields[2]]) === []) {
            return null;
        }

        if (in_array('', $fields, true)) {
            throw new InvalidImportMapping('Whose data is this? needs a person, a relation and a kind.');
        }

        [$nodeId, $relation, $label] = $fields;

        if (! in_array($label, $mappedLabels, true)) {
            throw new InvalidImportMapping("Whose data is this? points to {$label}, which the mapping does not read.");
        }

        return new self($nodeId, $ontology->assertRelationship($relation, self::PERSON, $label), $label);
    }

    /**
     * The batch columns of an owner, or of none.
     *
     * @return array{owner_node_id: string|null, owner_relation: string|null, owner_label: string|null}
     */
    public static function columns(?self $owner): array
    {
        return ['owner_node_id' => $owner?->nodeId, 'owner_relation' => $owner?->relation, 'owner_label' => $owner?->label];
    }
}
