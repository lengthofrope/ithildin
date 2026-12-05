<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the record of merged nodes: each removed node id of a realm points at the node it lives on as, through the amendment that merged it.
     */
    public function up(): void
    {
        Schema::create('node_redirects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained();
            $table->string('from_id');
            $table->string('to_id');
            $table->foreignId('amendment_id')->constrained('graph_amendments');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['realm_id', 'from_id']);
        });
    }

    /**
     * Drop the node redirects table.
     */
    public function down(): void
    {
        Schema::dropIfExists('node_redirects');
    }
};
