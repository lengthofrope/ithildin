<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store the names of a SAME_AS proposal as text, since entity names and titles in the graph have no length limit.
     */
    public function up(): void
    {
        Schema::table('same_as_proposals', function (Blueprint $table) {
            $table->text('name_a')->change();
            $table->text('name_b')->change();
        });
    }

    /**
     * Narrow the names back to strings of at most 255 characters.
     */
    public function down(): void
    {
        Schema::table('same_as_proposals', function (Blueprint $table) {
            $table->string('name_a')->change();
            $table->string('name_b')->change();
        });
    }
};
