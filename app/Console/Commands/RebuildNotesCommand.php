<?php

namespace App\Console\Commands;

use App\Graph\NoteGraphWriter;
use App\Models\Realm;
use App\Notes\RealmEmbedder;
use Illuminate\Console\Command;

/**
 * Recreates the Note and NoteChunk nodes and their embeddings from the notes in PostgreSQL.
 */
class RebuildNotesCommand extends Command
{
    protected $signature = 'ithildin:rebuild-notes {--realm= : Only rebuild this realm id}';

    protected $description = 'Recreate the Note nodes and embeddings in Neo4j from PostgreSQL';

    /**
     * Clear the note nodes in scope and embed every note in scope again.
     */
    public function handle(NoteGraphWriter $graph, RealmEmbedder $embedder): int
    {
        $realmOption = $this->option('realm');

        if ($realmOption !== null && ! ctype_digit((string) $realmOption)) {
            $this->error("Realm {$realmOption} is not a realm id.");

            return self::FAILURE;
        }

        $realms = $realmOption === null ? Realm::query()->orderBy('id')->get() : Realm::query()->whereKey($realmOption)->get();

        if ($realmOption !== null && $realms->isEmpty()) {
            $this->error("Realm {$realmOption} does not exist.");

            return self::FAILURE;
        }

        $graph->clear($realmOption === null ? null : (int) $realmOption);
        $failed = 0;

        foreach ($realms as $realm) {
            $result = $embedder->embed($realm);
            $failed += $result['failed'];
            $this->line("{$realm->name}: {$result['embedded']} embedded, {$result['failed']} failed");
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
