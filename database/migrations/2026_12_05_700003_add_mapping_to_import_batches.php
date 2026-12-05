<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the mapping a batch was last proposed with.
     */
    public function up(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->json('mapping')->nullable()->after('import_preset_id');
        });
    }

    /**
     * Drop the proposed mapping.
     */
    public function down(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->dropColumn('mapping');
        });
    }
};
