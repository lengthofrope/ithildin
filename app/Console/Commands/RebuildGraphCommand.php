<?php

namespace App\Console\Commands;

use App\Graph\GraphRebuilder;
use App\Models\Realm;
use Illuminate\Console\Command;

/**
 * Rebuilds the ontology graph of one realm, or of every realm, from note facts and approved import rows.
 */
class RebuildGraphCommand extends Command
{
    protected $signature = 'ithildin:rebuild-graph {realm? : Only rebuild this realm id}';

    protected $description = 'Recreate the ontology nodes and edges in Neo4j from note facts and import rows';

    /**
     * Rebuild every realm in scope and print what was replayed.
     */
    public function handle(GraphRebuilder $rebuilder): int
    {
        $realmArgument = $this->argument('realm');
        $valid = $realmArgument === null || ctype_digit((string) $realmArgument);
        $realms = match (true) {
            ! $valid => collect(),
            $realmArgument === null => Realm::query()->orderBy('id')->get(),
            default => Realm::query()->whereKey((int) $realmArgument)->get(),
        };

        if ($realmArgument !== null && $realms->isEmpty()) {
            $this->error("Realm {$realmArgument} does not exist.");

            return self::FAILURE;
        }

        foreach ($realms as $realm) {
            $counts = $rebuilder->rebuild($realm);
            $this->line("{$realm->name}: {$counts['facts']} facts, {$counts['rows']} import rows replayed");
        }

        return self::SUCCESS;
    }
}
