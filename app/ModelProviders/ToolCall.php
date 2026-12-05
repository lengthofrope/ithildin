<?php

namespace App\ModelProviders;

/**
 * One call of a tool the model asked for, with the id its result must answer to.
 */
final readonly class ToolCall
{
    /**
     * Create the call.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $arguments,
    ) {
    }
}
