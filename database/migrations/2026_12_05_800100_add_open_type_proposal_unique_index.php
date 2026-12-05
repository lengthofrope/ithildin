<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Allow one open proposal per kind and name, so concurrent extractions proposing the same type share one row.
     */
    public function up(): void
    {
        DB::statement("CREATE UNIQUE INDEX ontology_type_proposals_open_kind_name_unique ON ontology_type_proposals (kind, name) WHERE status = 'proposed'");
    }

    /**
     * Drop the partial unique index.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS ontology_type_proposals_open_kind_name_unique');
    }
};
