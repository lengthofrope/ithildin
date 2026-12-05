<?php

namespace App\Querying;

/**
 * A read-only tool the query model can call; permissions are applied inside run(), never in the prompt.
 */
interface AgentTool
{
    /**
     * The name the model calls the tool by.
     */
    public function name(): string;

    /**
     * What the tool does, for the model.
     */
    public function description(): string;

    /**
     * The JSON schema of the tool's arguments.
     *
     * @return array<string, mixed>
     */
    public function parameters(): array;

    /**
     * Run the tool for the caller in the context; invalid arguments and refusals give an error result instead of an exception.
     *
     * @param ToolContext $context the caller and realm
     * @param array<string, mixed> $arguments the arguments the model sent
     */
    public function run(ToolContext $context, array $arguments): ToolResult;
}
