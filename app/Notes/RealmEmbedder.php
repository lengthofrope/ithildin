<?php

namespace App\Notes;

use App\Models\Note;
use App\Models\Realm;
use Throwable;

/**
 * Embeds every note of a realm one after the other, marking the ones that fail instead of stopping.
 */
class RealmEmbedder
{
    /**
     * @param NoteEmbedder $embedder Embeds a single note.
     */
    public function __construct(private readonly NoteEmbedder $embedder)
    {
    }

    /**
     * Embed all notes of the realm that were not withdrawn.
     *
     * @return array{embedded: int, failed: int}
     */
    public function embed(Realm $realm): array
    {
        $result = ['embedded' => 0, 'failed' => 0];

        foreach (Note::query()->where('realm_id', $realm->id)->whereNull('withdrawn_at')->orderBy('created_at')->orderBy('id')->cursor() as $note) {
            try {
                $this->embedder->embed($note);
                $result['embedded']++;
            } catch (Throwable $failure) {
                $this->embedder->markFailed($note, $failure, 1);
                $result['failed']++;
            }
        }

        return $result;
    }
}
