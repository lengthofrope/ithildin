<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the realm-scoped log of every request enrichment sends to an external source.
     */
    public function up(): void
    {
        Schema::create('enrichment_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained()->cascadeOnDelete();
            $table->string('source');
            $table->string('operation');
            $table->string('external_id');
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->boolean('succeeded');
            $table->string('error_class')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['realm_id', 'created_at']);
        });
    }

    /**
     * Drop the enrichment call log.
     */
    public function down(): void
    {
        Schema::dropIfExists('enrichment_calls');
    }
};
