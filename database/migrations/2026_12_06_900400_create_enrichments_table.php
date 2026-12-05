<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the realm-scoped enrichments: one row per entity, source and external id, holding the stored result the graph is written and rebuilt from.
     */
    public function up(): void
    {
        Schema::create('enrichments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained()->cascadeOnDelete();
            $table->string('node_id');
            $table->string('label');
            $table->string('source');
            $table->string('external_id');
            $table->string('status')->default('queued');
            $table->text('reason')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('result')->nullable();
            $table->json('dropped')->nullable();
            $table->timestamp('written_at', 6)->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['realm_id', 'node_id', 'source', 'external_id']);
            $table->index(['realm_id', 'status']);
        });
    }

    /**
     * Drop the enrichments.
     */
    public function down(): void
    {
        Schema::dropIfExists('enrichments');
    }
};
