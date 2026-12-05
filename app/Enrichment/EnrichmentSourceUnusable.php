<?php

namespace App\Enrichment;

use RuntimeException;

/**
 * Thrown when a source is enabled while it lacks what it needs to send a request: its key or the contact for the user agent.
 */
class EnrichmentSourceUnusable extends RuntimeException
{
    /**
     * The refusal for a source that needs a key and has none.
     */
    public static function missingKey(EnrichmentSource $source): self
    {
        return new self("{$source->label()} needs a key before it can be enabled.");
    }

    /**
     * The refusal for a source that needs a contact in the user agent while none is configured.
     */
    public static function missingContact(EnrichmentSource $source): self
    {
        return new self("{$source->label()} needs a contact in ENRICHMENT_CONTACT before it can be enabled.");
    }
}
