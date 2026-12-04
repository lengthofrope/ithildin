<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the immutable notes table.
     */
    public function up(): void
    {
        Schema::create('notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('realm_id')->constrained();
            $table->foreignId('author_id')->constrained('users');
            $table->text('text');
            $table->string('visibility');
            $table->string('origin');
            $table->string('client_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['author_id', 'client_id']);
            $table->index(['realm_id', 'created_at']);
        });
    }

    /**
     * Drop the notes table.
     */
    public function down(): void
    {
        Schema::dropIfExists('notes');
    }
};
