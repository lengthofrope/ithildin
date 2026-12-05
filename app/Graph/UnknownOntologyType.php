<?php

namespace App\Graph;

use RuntimeException;

/**
 * Thrown when a label, property or relationship type is not part of the ontology.
 */
class UnknownOntologyType extends RuntimeException
{
    /**
     * Build the exception for an unknown label.
     */
    public static function label(string $label): self
    {
        return new self("Unknown ontology label: {$label}");
    }

    /**
     * Build the exception for a property the label does not allow.
     */
    public static function property(string $label, string $property): self
    {
        return new self("Unknown property {$property} for ontology label {$label}");
    }

    /**
     * Build the exception for an unknown relationship type.
     */
    public static function relationship(string $type): self
    {
        return new self("Unknown ontology relationship type: {$type}");
    }

    /**
     * Build the exception for a known relationship type used between labels it does not allow.
     */
    public static function endpoints(string $type, string $startLabel, string $endLabel): self
    {
        return new self("Ontology relationship type {$type} does not allow {$startLabel} to {$endLabel}");
    }
}
