<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the tables for extraction runs, their proposed items and proposed ontology types.
     */
    public function up(): void
    {
        Schema::create('extractions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('note_id')->constrained('notes');
            $table->foreignId('realm_id')->constrained();
            $table->string('status');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->json('report')->nullable();
            $table->string('output_hash', 64)->nullable();
            $table->string('model')->nullable();
            $table->timestamps();

            $table->index(['realm_id', 'status']);
            $table->index('note_id');
        });

        Schema::create('extraction_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('extraction_id')->constrained()->cascadeOnDelete();
            $table->foreignId('realm_id')->constrained();
            $table->string('kind');
            $table->string('key');
            $table->json('proposal');
            $table->json('edited')->nullable();
            $table->json('suggested_match')->nullable();
            $table->string('linked_node_id')->nullable();
            $table->decimal('confidence', 4, 3)->nullable();
            $table->string('status');
            $table->boolean('duplicate_of_existing')->default(false);
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['extraction_id', 'key']);
            $table->index(['realm_id', 'status']);
        });

        Schema::create('ontology_type_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained();
            $table->string('kind');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status');
            $table->foreignId('extraction_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'kind', 'name']);
        });
    }

    /**
     * Drop the extraction tables.
     */
    public function down(): void
    {
        Schema::dropIfExists('ontology_type_proposals');
        Schema::dropIfExists('extraction_items');
        Schema::dropIfExists('extractions');
    }
};
