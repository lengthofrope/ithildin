<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Seed "Ollama local" with the configured embeddings and chat models and make it the default for every role, unless the provider already exists.
     */
    public function up(): void
    {
        if (DB::table('model_providers')->where('name', 'Ollama local')->exists()) {
            return;
        }

        $now = now();
        $providerId = DB::table('model_providers')->insertGetId([
            'name' => 'Ollama local',
            'driver' => 'ollama',
            'base_url' => config('ithildin.ollama.base_url'),
            'enabled' => true,
            'data_location' => 'local',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $embeddingsId = DB::table('provider_models')->insertGetId([
            'model_provider_id' => $providerId,
            'name' => config('ithildin.ollama.embedding_model'),
            'embeddings' => true,
            'dimensions' => config('ithildin.ollama.embedding_dimensions'),
            'document_prefix' => config('ithildin.ollama.document_prefix'),
            'query_prefix' => config('ithildin.ollama.query_prefix'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $chatId = DB::table('provider_models')->insertGetId([
            'model_provider_id' => $providerId,
            'name' => config('ithildin.ollama.chat_model'),
            'structured_output' => true,
            'tool_calling' => true,
            'context_size' => config('ithildin.ollama.chat_context_size'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (['embeddings' => $embeddingsId, 'query' => $chatId, 'extraction' => $chatId] as $role => $modelId) {
            DB::table('model_role_defaults')->insertOrIgnore([
                'role' => $role,
                'provider_model_id' => $modelId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * Leave the seeded provider in place; it may already serve realms and logged calls.
     */
    public function down(): void
    {
    }
};
