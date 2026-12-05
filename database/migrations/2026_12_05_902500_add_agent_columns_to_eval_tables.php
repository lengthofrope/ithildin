<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record how a run asked its questions and, per answer, who answered, why the fallback did and which tools ran; existing rows were asked through RAG.
     */
    public function up(): void
    {
        Schema::table('eval_runs', function (Blueprint $table) {
            $table->string('mode')->default('rag');
        });

        Schema::table('eval_answers', function (Blueprint $table) {
            $table->string('mode_used')->default('rag');
            $table->string('fallback_reason')->nullable();
            $table->json('tool_calls')->nullable();
        });
    }

    /**
     * Drop the agent columns.
     */
    public function down(): void
    {
        Schema::table('eval_answers', function (Blueprint $table) {
            $table->dropColumn(['mode_used', 'fallback_reason', 'tool_calls']);
        });

        Schema::table('eval_runs', function (Blueprint $table) {
            $table->dropColumn('mode');
        });
    }
};
