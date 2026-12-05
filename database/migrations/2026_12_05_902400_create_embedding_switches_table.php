<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the embedding switches: a realm's move from one embeddings model to another, re-embedding its notes in the background while search keeps the old model (ADR-024).
     */
    public function up(): void
    {
        Schema::create('embedding_switches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained('realms')->cascadeOnDelete();
            $table->foreignId('from_provider_model_id')->nullable()->constrained('provider_models')->nullOnDelete();
            $table->foreignId('to_provider_model_id')->constrained('provider_models')->cascadeOnDelete();
            $table->string('status')->default('queued');
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('embedded')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->text('error')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['realm_id', 'status']);
        });
    }

    /**
     * Drop the embedding switches.
     */
    public function down(): void
    {
        Schema::dropIfExists('embedding_switches');
    }
};
