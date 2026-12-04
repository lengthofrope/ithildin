<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the realm-scoped eval runs and the answer stored for every question of a run.
     */
    public function up(): void
    {
        Schema::create('eval_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained()->cascadeOnDelete();
            $table->foreignId('embedding_model_id')->constrained('provider_models');
            $table->foreignId('query_model_id')->constrained('provider_models');
            $table->unsignedSmallInteger('k');
            $table->double('min_similarity');
            $table->boolean('is_baseline')->default(false);
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['realm_id', 'is_baseline']);
        });

        Schema::create('eval_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('eval_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('realm_id')->constrained()->cascadeOnDelete();
            $table->string('question_id');
            $table->string('question_type');
            $table->text('answer')->nullable();
            $table->text('error')->nullable();
            $table->json('retrieved_note_ids');
            $table->json('cited_note_ids');
            $table->double('recall')->nullable();
            $table->string('judgement')->nullable();
            $table->timestamps();

            $table->unique(['eval_run_id', 'question_id']);
        });
    }

    /**
     * Drop the eval tables.
     */
    public function down(): void
    {
        Schema::dropIfExists('eval_answers');
        Schema::dropIfExists('eval_runs');
    }
};
