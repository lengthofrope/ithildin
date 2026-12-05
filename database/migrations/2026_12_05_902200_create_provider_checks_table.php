<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the global log of provider tests and tokens-per-second measurements, which have no realm and so cannot go in model_calls.
     */
    public function up(): void
    {
        Schema::create('provider_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('model_provider_id')->constrained()->cascadeOnDelete();
            $table->foreignId('provider_model_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind');
            $table->boolean('succeeded');
            $table->text('message')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->float('tokens_per_second')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['model_provider_id', 'created_at']);
        });
    }

    /**
     * Drop the provider checks.
     */
    public function down(): void
    {
        Schema::dropIfExists('provider_checks');
    }
};
