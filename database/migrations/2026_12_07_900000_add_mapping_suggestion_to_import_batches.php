<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the mapping suggestion of a batch with its status and failure reason.
     */
    public function up(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->json('mapping_suggestion')->nullable()->after('owner_label');
            $table->string('mapping_suggestion_status')->nullable()->after('mapping_suggestion');
            $table->text('mapping_suggestion_reason')->nullable()->after('mapping_suggestion_status');
        });
    }

    /**
     * Drop the mapping suggestion of a batch.
     */
    public function down(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->dropColumn(['mapping_suggestion', 'mapping_suggestion_status', 'mapping_suggestion_reason']);
        });
    }
};
