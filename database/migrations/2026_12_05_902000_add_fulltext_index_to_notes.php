<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Index the simple tsvector of the note text for hybrid note search, without adding a column to the immutable notes table (ADR-022).
     */
    public function up(): void
    {
        DB::statement("CREATE INDEX notes_text_fulltext_index ON notes USING gin (to_tsvector('simple', text))");
    }

    /**
     * Drop the fulltext index.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS notes_text_fulltext_index');
    }
};
