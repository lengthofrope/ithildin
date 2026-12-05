<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the open facts a proposed edge closes when it is approved, each as edge id and description.
     */
    public function up(): void
    {
        Schema::table('extraction_items', function (Blueprint $table) {
            $table->json('closes')->nullable()->after('options');
        });
    }

    /**
     * Drop what proposed edges close.
     */
    public function down(): void
    {
        Schema::table('extraction_items', function (Blueprint $table) {
            $table->dropColumn('closes');
        });
    }
};
