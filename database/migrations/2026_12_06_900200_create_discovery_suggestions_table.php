<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the discovery suggestions: per realm, an item suggested to one person because another person with at least three shared taste neighbours likes it, with the shared count as score and the ids of the edges it is based on, so a viewer only sees it when every one of those edges is visible to them.
     */
    public function up(): void
    {
        Schema::create('discovery_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained('realms')->cascadeOnDelete();
            $table->string('for_person_id');
            $table->string('via_person_id');
            $table->string('item_node_id');
            $table->unsignedInteger('score');
            $table->json('basis_edge_ids');
            $table->timestamp('computed_at');
            $table->timestamps();

            $table->unique(['realm_id', 'for_person_id', 'item_node_id']);
        });
    }

    /**
     * Drop the discovery suggestions.
     */
    public function down(): void
    {
        Schema::dropIfExists('discovery_suggestions');
    }
};
