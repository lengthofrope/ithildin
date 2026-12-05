<?php

namespace App\Console\Commands;

use App\Graph\GraphSchema;
use Illuminate\Console\Command;

/**
 * Applies the ontology's Neo4j constraints and indexes.
 */
class GraphSchemaCommand extends Command
{
    protected $signature = 'ithildin:graph-schema';

    protected $description = 'Create the Neo4j constraints and indexes the ontology needs';

    /**
     * Apply the schema and print what was created.
     */
    public function handle(GraphSchema $schema): int
    {
        $created = $schema->apply();

        if ($created === []) {
            $this->line('Nothing to change; the graph schema is up to date.');

            return self::SUCCESS;
        }

        foreach ($created as $name) {
            $this->line("Created {$name}");
        }

        return self::SUCCESS;
    }
}
