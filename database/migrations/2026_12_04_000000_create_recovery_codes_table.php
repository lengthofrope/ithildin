<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the table that holds the hashes of each user's unused recovery codes.
     */
    public function up(): void
    {
        Schema::create('recovery_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash');
            $table->timestamps();
        });
    }

    /**
     * Drop the recovery codes table.
     */
    public function down(): void
    {
        Schema::dropIfExists('recovery_codes');
    }
};
