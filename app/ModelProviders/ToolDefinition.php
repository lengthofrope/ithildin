<?php

namespace App\ModelProviders;

/**
 * A tool offered to the model: its name, what it does and the JSON schema of its arguments.
 */
final readonly class ToolDefinition
{
    /**
     * Create the definition.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $parameters,
    ) {
    }
}
