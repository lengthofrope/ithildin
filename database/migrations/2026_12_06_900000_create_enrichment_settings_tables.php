<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the global enrichment switch and the per-source settings, all switched off and without keys.
     */
    public function up(): void
    {
        Schema::create('enrichment_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });

        Schema::create('enrichment_sources', function (Blueprint $table) {
            $table->id();
            $table->string('source')->unique();
            $table->boolean('enabled')->default(false);
            $table->text('api_key')->nullable();
            $table->timestamps();
        });

        $now = now();

        DB::table('enrichment_settings')->insert(['enabled' => false, 'created_at' => $now, 'updated_at' => $now]);

        DB::table('enrichment_sources')->insert(array_map(
            fn (string $source): array => ['source' => $source, 'enabled' => false, 'created_at' => $now, 'updated_at' => $now],
            ['discogs', 'tmdb', 'musicbrainz'],
        ));
    }

    /**
     * Drop the enrichment settings tables.
     */
    public function down(): void
    {
        Schema::dropIfExists('enrichment_sources');
        Schema::dropIfExists('enrichment_settings');
    }
};
