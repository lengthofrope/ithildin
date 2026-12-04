<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the global provider catalogue, the realm overrides per role and the realm-scoped model call log.
     */
    public function up(): void
    {
        Schema::create('model_providers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('driver');
            $table->string('base_url');
            $table->text('api_key')->nullable();
            $table->boolean('enabled')->default(true);
            $table->string('data_location');
            $table->timestamps();
        });

        Schema::create('provider_models', function (Blueprint $table) {
            $table->id();
            $table->foreignId('model_provider_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->boolean('embeddings')->default(false);
            $table->unsignedInteger('dimensions')->nullable();
            $table->boolean('structured_output')->default(false);
            $table->boolean('tool_calling')->default(false);
            $table->unsignedInteger('context_size')->nullable();
            $table->string('document_prefix')->nullable();
            $table->string('query_prefix')->nullable();
            $table->timestamps();

            $table->unique(['model_provider_id', 'name']);
        });

        Schema::create('model_role_defaults', function (Blueprint $table) {
            $table->id();
            $table->string('role')->unique();
            $table->foreignId('provider_model_id')->constrained();
            $table->timestamps();
        });

        Schema::create('realm_model_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->foreignId('provider_model_id')->constrained();
            $table->timestamps();

            $table->unique(['realm_id', 'role']);
        });

        Schema::create('model_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->string('operation');
            $table->foreignId('model_provider_id')->constrained();
            $table->foreignId('provider_model_id')->constrained();
            $table->unsignedInteger('duration_ms');
            $table->boolean('succeeded');
            $table->string('error_class')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['realm_id', 'created_at']);
        });
    }

    /**
     * Drop the provider tables.
     */
    public function down(): void
    {
        Schema::dropIfExists('model_calls');
        Schema::dropIfExists('realm_model_settings');
        Schema::dropIfExists('model_role_defaults');
        Schema::dropIfExists('provider_models');
        Schema::dropIfExists('model_providers');
    }
};
