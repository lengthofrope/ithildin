<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Let invitation events exist without a subject user and link every event to the invitation it belongs to.
     */
    public function up(): void
    {
        Schema::table('membership_events', function (Blueprint $table) {
            $table->foreignId('subject_id')->nullable()->change();
            $table->foreignId('invitation_id')->nullable()->after('subject_id')->constrained()->nullOnDelete();
        });
    }

    /**
     * Drop the invitation link and require a subject user again; fails while events without a subject exist.
     */
    public function down(): void
    {
        Schema::table('membership_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invitation_id');
            $table->foreignId('subject_id')->nullable(false)->change();
        });
    }
};
