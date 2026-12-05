<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the log of membership changes: who changed whose membership in which realm, and the role before and after.
     */
    public function up(): void
    {
        Schema::create('membership_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('subject_id')->constrained('users')->cascadeOnDelete();
            $table->string('action');
            $table->string('old_role')->nullable();
            $table->string('new_role')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['realm_id', 'created_at']);
        });
    }

    /**
     * Drop the membership log.
     */
    public function down(): void
    {
        Schema::dropIfExists('membership_events');
    }
};
