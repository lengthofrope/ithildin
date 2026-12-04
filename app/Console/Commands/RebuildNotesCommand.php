<?php

namespace App\Console\Commands;

use App\Graph\NoteGraphWriter;
use App\Models\Realm;
use App\Notes\RealmEmbedder;
use Illuminate\Console\Command;

/**
 * Rewrites the Note and NoteChunk nodes and their embeddings from the notes in PostgreSQL and prunes the leftovers.
 */
class RebuildNotesCommand extends Command
{
    protected $signature = 'ithildin:rebuild-notes {--realm= : Only rebuild this realm id}';

    protected $description = 'Recreate the Note nodes and embeddings in Neo4j from PostgreSQL';

    /**
     * Embed every note in scope again, then prune the nodes PostgreSQL no longer backs; failing notes keep their nodes.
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

        $failed = 0;

        foreach ($realms as $realm) {
            $result = $embedder->embed($realm);
            $failed += $result['failed'];
            $this->line("{$realm->name}: {$result['embedded']} embedded, {$result['failed']} failed");
        }

        $graph->prune($realmOption === null ? null : (int) $realmOption);

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
