<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the table holding the approved graph write behind each manual note.
     */
    public function up(): void
    {
        Schema::create('note_facts', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('note_id')->constrained('notes');
            $table->foreignId('realm_id')->constrained();
            $table->json('payload');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['realm_id', 'id']);
        });
    }

    /**
     * Drop the note facts table.
     */
    public function down(): void
    {
        Schema::dropIfExists('note_facts');
    }
};
