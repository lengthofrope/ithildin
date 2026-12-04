<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the table that tracks the embedding status of each note outside the immutable notes table.
     */
    public function up(): void
    {
        Schema::create('note_embeddings', function (Blueprint $table) {
            $table->uuid('note_id')->primary();
            $table->foreign('note_id')->references('id')->on('notes');
            $table->foreignId('realm_id')->constrained();
            $table->string('status');
            $table->foreignId('provider_model_id')->nullable()->constrained('provider_models');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('embedded_at')->nullable();
            $table->timestamps();

            $table->index(['realm_id', 'status']);
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('note_embeddings');
    }
};
