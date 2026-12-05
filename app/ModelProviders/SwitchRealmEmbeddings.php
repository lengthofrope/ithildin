<?php

namespace App\ModelProviders;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued job that embeds every note of a realm with the target model of its embedding switch and moves the realm to it once all notes are embedded (ADR-024).
 */
class SwitchRealmEmbeddings implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * @param int $switchId The embedding switch to carry out.
     */
    public function __construct(public readonly int $switchId)
    {
        $this->afterCommit();
    }

    /**
     * Carry out the switch.
     */
    public function handle(): void
    {
    }
}
