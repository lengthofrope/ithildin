<?php

namespace App\Extraction;

use App\Graph\Ontology;

/**
 * The part of the ontology an extraction may propose: every entity label and relationship type except the note label and the links only the app or an admin makes.
 */
class ExtractableTypes
{
    private const EXCLUDED_LABELS = ['Note'];

    private const EXCLUDED_RELATIONSHIPS = ['SAME_AS', 'MENTIONED_IN'];

    /**
     * @param Ontology $ontology the only reader of the ontology config
     */
    public function __construct(private readonly Ontology $ontology)
    {
    }

    /**
     * The labels an extraction may propose nodes with.
     *
     * @return list<string>
     */
    public function labels(): array
    {
        return array_values(array_diff($this->ontology->labels(), self::EXCLUDED_LABELS));
    }

    /**
     * The canonical relationship types an extraction may propose edges with.
     *
     * @return list<string>
     */
    public function relationshipTypes(): array
    {
        return array_values(array_diff($this->ontology->relationshipTypes(), self::EXCLUDED_RELATIONSHIPS));
    }

    /**
     * Whether an extraction may propose nodes with the label.
     */
    public function allowsLabel(string $label): bool
    {
        return in_array($label, $this->labels(), true);
    }

    /**
     * Whether an extraction may propose edges with the canonical relationship type.
     */
    public function allowsRelationship(string $type): bool
    {
        return in_array($type, $this->relationshipTypes(), true);
    }
}
