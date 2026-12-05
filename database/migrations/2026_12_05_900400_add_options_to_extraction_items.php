<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the candidate ids an ambiguous relational phrase offers the reviewer for a proposed node.
     */
    public function up(): void
    {
        Schema::table('extraction_items', function (Blueprint $table) {
            $table->json('options')->nullable()->after('suggested_match');
        });
    }

    /**
     * Drop the options of proposed nodes.
     */
    public function down(): void
    {
        Schema::table('extraction_items', function (Blueprint $table) {
            $table->dropColumn('options');
        });
    }
};
