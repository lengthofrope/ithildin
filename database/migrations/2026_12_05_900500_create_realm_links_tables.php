<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the links between two realms (in id order, at most one active per pair) and the SAME_AS proposals a link raises, one per node pair; both tables span two realms by design (no single `realm_id`, so they are global tables) and are managed by global admins only.
     */
    public function up(): void
    {
        Schema::create('realm_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_a_id')->constrained('realms');
            $table->foreignId('realm_b_id')->constrained('realms');
            $table->foreignId('linked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('linked_at');
            $table->foreignId('unlinked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('unlinked_at')->nullable();

            $table->index(['realm_a_id', 'realm_b_id']);
        });

        DB::statement('ALTER TABLE realm_links ADD CONSTRAINT realm_links_realms_in_order CHECK (realm_a_id < realm_b_id)');
        DB::statement('CREATE UNIQUE INDEX realm_links_one_active ON realm_links (realm_a_id, realm_b_id) WHERE unlinked_at IS NULL');

        Schema::create('same_as_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('realm_link_id')->constrained('realm_links');
            $table->string('node_a_id');
            $table->string('node_b_id');
            $table->string('label');
            $table->string('name_a');
            $table->string('name_b');
            $table->string('status')->default('open');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['realm_link_id', 'node_a_id', 'node_b_id']);
        });
    }

    /**
     * Drop the SAME_AS proposals and the realm links.
     */
    public function down(): void
    {
        Schema::dropIfExists('same_as_proposals');
        Schema::dropIfExists('realm_links');
    }
};
