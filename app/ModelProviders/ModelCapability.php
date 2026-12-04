<?php

namespace App\ModelProviders;

/**
 * The capabilities a provider model can have; each value is the name of its flag column on provider_models.
 */
enum ModelCapability: string
{
    case Embeddings = 'embeddings';
    case StructuredOutput = 'structured_output';
    case ToolCalling = 'tool_calling';
}
