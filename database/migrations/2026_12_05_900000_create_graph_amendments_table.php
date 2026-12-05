<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the append-only record of graph changes that are not new facts, such as closing an edge.
     */
    public function up(): void
    {
        Schema::create('graph_amendments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained();
            $table->string('kind');
            $table->string('edge_id')->nullable();
            $table->json('node_ids')->nullable();
            $table->json('payload');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('source_note_id')->nullable()->constrained('notes');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['realm_id', 'created_at']);
            $table->index('edge_id');
        });
    }

    /**
     * Drop the graph amendments table.
     */
    public function down(): void
    {
        Schema::dropIfExists('graph_amendments');
    }
};
