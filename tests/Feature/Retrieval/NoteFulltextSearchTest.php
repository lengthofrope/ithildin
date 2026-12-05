<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * The definition of the notes fulltext index, or null when it does not exist.
 */
function notesFulltextIndex(): ?string
{
    return DB::table('pg_indexes')->where('tablename', 'notes')->where('indexname', 'notes_text_fulltext_index')->value('indexdef');
}

it('has a GIN index on the simple tsvector of the note text and leaves the notes columns alone', function () {
    expect(notesFulltextIndex())->toContain('USING gin')->toContain("to_tsvector('simple'::regconfig, text)")
        ->and(DB::getSchemaBuilder()->getColumnListing('notes'))->not->toContain('text_tsv');
});

it('drops the index when the migration is rolled back', function () {
    $migration = require database_path('migrations/2026_12_05_902000_add_fulltext_index_to_notes.php');
    $columns = DB::getSchemaBuilder()->getColumnListing('notes');

    $migration->down();

    expect(notesFulltextIndex())->toBeNull()
        ->and(DB::getSchemaBuilder()->getColumnListing('notes'))->toBe($columns);

    $migration->up();
});
