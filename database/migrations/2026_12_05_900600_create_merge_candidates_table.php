<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the merge candidates: pairs of nodes of one label in a realm that the duplicate check found to share a normalised name or alias; a pair is stored once (node ids in order) and keeps its decision.
     */
    public function up(): void
    {
        Schema::create('merge_candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained('realms')->cascadeOnDelete();
            $table->string('node_a_id');
            $table->string('node_b_id');
            $table->string('label');
            $table->string('name_a');
            $table->string('name_b');
            $table->string('reason');
            $table->string('status')->default('open');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['realm_id', 'node_a_id', 'node_b_id']);
        });
    }

    /**
     * Drop the merge candidates.
     */
    public function down(): void
    {
        Schema::dropIfExists('merge_candidates');
    }
};
