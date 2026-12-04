<?php

namespace App\ModelProviders;

/**
 * The jobs the application asks a model to do; code asks the factory for a client by role, never by vendor.
 */
enum ModelRole: string
{
    case Embeddings = 'embeddings';
    case Query = 'query';
    case Extraction = 'extraction';

    /**
     * The capability a model must have to serve this role.
     */
    public function requiredCapability(): ModelCapability
    {
        return match ($this) {
            self::Embeddings => ModelCapability::Embeddings,
            self::Query => ModelCapability::ToolCalling,
            self::Extraction => ModelCapability::StructuredOutput,
        };
    }
}
