<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Link notes to import batches and rows to notes, and let a note be withdrawn.
     */
    public function up(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->string('kind')->default('structured')->after('realm_id');
        });

        Schema::table('notes', function (Blueprint $table) {
            $table->foreignId('import_batch_id')->nullable()->constrained('import_batches');
            $table->json('metadata')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
        });

        Schema::table('import_rows', function (Blueprint $table) {
            $table->foreignUuid('note_id')->nullable()->constrained('notes');
        });
    }

    /**
     * Drop the import and withdrawal columns.
     */
    public function down(): void
    {
        Schema::table('import_rows', function (Blueprint $table) {
            $table->dropConstrainedForeignId('note_id');
        });

        Schema::table('notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('import_batch_id');
            $table->dropColumn(['metadata', 'withdrawn_at']);
        });

        Schema::table('import_batches', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
