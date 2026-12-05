<?php

namespace App\Querying;

/**
 * Why the fixed pipeline answered instead of the agent loop.
 */
enum FallbackReason: string
{
    case NoToolCalling = 'no_tool_calling';
    case StepLimit = 'step_limit';
    case Malformed = 'malformed';
    case ModelFailed = 'model_failed';

    /**
     * A short explanation for the fallback notice.
     */
    public function description(): string
    {
        return match ($this) {
            self::NoToolCalling => 'The query model cannot call tools.',
            self::StepLimit => 'The agent did not reach an answer within the step limit.',
            self::Malformed => 'The query model kept replying with unusable tool calls.',
            self::ModelFailed => 'The query model failed during the agent run.',
        };
    }
}
