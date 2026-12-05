<?php

use App\Models\ImportBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('creates the extraction tables with a realm foreign key', function (string $table) {
    expect(Schema::hasTable($table))->toBeTrue();

    $foreignKeys = collect(Schema::getForeignKeys($table))
        ->filter(fn (array $key) => $key['columns'] === ['realm_id'] && $key['foreign_table'] === 'realms');

    expect($foreignKeys)->toHaveCount(1);
})->with(['extractions', 'extraction_items', 'ontology_type_proposals']);

it('adds the import and withdrawal columns to existing tables', function (string $table, string $column) {
    expect(Schema::hasColumn($table, $column))->toBeTrue();
})->with([
    ['notes', 'import_batch_id'],
    ['notes', 'metadata'],
    ['notes', 'withdrawn_at'],
    ['import_batches', 'kind'],
    ['import_rows', 'note_id'],
]);

it('defaults the kind of a batch inserted without one to structured', function () {
    $batch = ImportBatch::factory()->create();

    expect(DB::table('import_batches')->where('id', $batch->id)->value('kind'))->toBe('structured');
});
