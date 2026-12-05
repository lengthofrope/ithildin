<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mark providers that forward requests to an upstream model host, and realms whose data may only reach local models.
     */
    public function up(): void
    {
        Schema::table('model_providers', function (Blueprint $table) {
            $table->boolean('forwards_upstream')->default(false);
        });

        Schema::table('realms', function (Blueprint $table) {
            $table->boolean('local_models_only')->default(false);
        });
    }

    /**
     * Drop both flags.
     */
    public function down(): void
    {
        Schema::table('realms', function (Blueprint $table) {
            $table->dropColumn('local_models_only');
        });

        Schema::table('model_providers', function (Blueprint $table) {
            $table->dropColumn('forwards_upstream');
        });
    }
};
