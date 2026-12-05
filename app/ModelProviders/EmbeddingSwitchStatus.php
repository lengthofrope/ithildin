<?php

namespace App\ModelProviders;

/**
 * Where an embedding switch stands: queued and running switches are open, done and failed ones are closed.
 */
enum EmbeddingSwitchStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';

    /**
     * Whether the switch is still under way, so the realm embeds new notes with its target too and no second switch may start.
     */
    public function isOpen(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }

    /**
     * The values of the open statuses, for queries.
     *
     * @return list<string>
     */
    public static function openValues(): array
    {
        return [self::Queued->value, self::Running->value];
    }
}
