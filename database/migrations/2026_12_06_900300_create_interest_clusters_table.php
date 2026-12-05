<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the realm-scoped interest clusters the discovery job stores: members, shared interests and the edges they rest on.
     */
    public function up(): void
    {
        Schema::create('interest_clusters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_id')->constrained()->cascadeOnDelete();
            $table->json('members');
            $table->json('interests');
            $table->json('basis_edge_ids');
            $table->timestamp('computed_at');
            $table->timestamps();

            $table->index('realm_id');
        });
    }

    /**
     * Drop the interest clusters.
     */
    public function down(): void
    {
        Schema::dropIfExists('interest_clusters');
    }
};
