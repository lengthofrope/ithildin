<?php

namespace App\Extraction;

/**
 * Whether a proposed ontology type was approved by an admin.
 */
enum OntologyTypeProposalStatus: string
{
    case Proposed = 'proposed';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
