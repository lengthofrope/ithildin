<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the single-use invitations to a realm: the invited role, name and relation, who invited, the hashed token and its lifecycle.
     */
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->string('name');
            $table->string('relation')->nullable();
            $table->foreignId('subject_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('inviter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['realm_id', 'accepted_at', 'revoked_at']);
        });
    }

    /**
     * Drop the invitations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invitations');
    }
};
