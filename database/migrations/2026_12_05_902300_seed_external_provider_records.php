<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Seed the disabled external providers of the briefing, without keys or models, each only when no provider of its name exists.
     */
    public function up(): void
    {
        $now = now();

        foreach ($this->providers() as $provider) {
            if (DB::table('model_providers')->where('name', $provider['name'])->exists()) {
                continue;
            }

            DB::table('model_providers')->insert([
                ...$provider,
                'enabled' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * Leave the records in place; an admin may have added a key and models.
     */
    public function down(): void
    {
    }

    /**
     * The external provider records to seed.
     *
     * @return list<array{name: string, driver: string, base_url: string, data_location: string, forwards_upstream: bool}>
     */
    private function providers(): array
    {
        return [
            [
                'name' => 'OpenRouter EU',
                'driver' => 'openai_compatible',
                'base_url' => 'https://eu.openrouter.ai/api/v1',
                'data_location' => 'eu',
                'forwards_upstream' => true,
            ],
            [
                'name' => 'Anthropic',
                'driver' => 'anthropic',
                'base_url' => 'https://api.anthropic.com',
                'data_location' => 'us',
                'forwards_upstream' => false,
            ],
        ];
    }
};
