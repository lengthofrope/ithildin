<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Lower the seeded Ollama local chat model from the old 32768-token default to the configured context size, now that the driver sends it as num_ctx; a size an admin already changed is kept.
     */
    public function up(): void
    {
        $providerId = DB::table('model_providers')->where('name', 'Ollama local')->value('id');
        if ($providerId === null) {
            return;
        }

        DB::table('provider_models')
            ->where('model_provider_id', $providerId)
            ->where('name', config('ithildin.ollama.chat_model'))
            ->where('context_size', 32768)
            ->update(['context_size' => config('ithildin.ollama.chat_context_size'), 'updated_at' => now()]);
    }

    /**
     * Leave the context size in place; the larger size does not fit the GPU the default model runs on.
     */
    public function down(): void
    {
    }
};
