<?php

namespace App\Graph;

/**
 * One node of a graph write: its ontology label, its id and the ontology properties to set.
 */
final readonly class NodeWrite
{
    /**
     * @param string $label the ontology label
     * @param string $id the node id, unique across the graph
     * @param array<string, mixed> $properties ontology properties of the label; scalars or lists of scalars
     * @param bool $createOnly write the node only when the graph lacks it; an existing node is left untouched
     * @param bool $fillMissing set only the properties an existing node lacks, as for a node written under the id of a node merged into it; create-only wins
     */
    public function __construct(
        public string $label,
        public string $id,
        public array $properties = [],
        public bool $createOnly = false,
        public bool $fillMissing = false,
    ) {
    }
}
