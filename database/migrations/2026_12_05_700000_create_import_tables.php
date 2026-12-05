<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the tables for import presets, batches and rows.
     */
    public function up(): void
    {
        Schema::create('import_presets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained();
            $table->string('name');
            $table->json('mapping');
            $table->foreignId('creator_id')->constrained('users');
            $table->timestamps();

            $table->unique(['realm_id', 'name']);
        });

        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained();
            $table->foreignId('uploader_id')->constrained('users');
            $table->foreignId('import_preset_id')->nullable()->constrained('import_presets')->nullOnDelete();
            $table->string('original_name');
            $table->string('stored_path');
            $table->string('sheet')->nullable();
            $table->string('visibility');
            $table->string('status');
            $table->json('counts')->nullable();
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('total_rows')->default(0);
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['realm_id', 'status']);
        });

        Schema::create('import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_batch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->string('row_hash', 64);
            $table->string('external_id')->nullable();
            $table->json('data');
            $table->json('proposal')->nullable();
            $table->json('decision')->nullable();
            $table->string('status');
            $table->timestamps();

            $table->unique(['import_batch_id', 'row_number']);
            $table->index('row_hash');
            $table->index('external_id');
        });
    }

    /**
     * Drop the import tables.
     */
    public function down(): void
    {
        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('import_batches');
        Schema::dropIfExists('import_presets');
    }
};
