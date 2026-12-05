<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the owner of a batch: the person node, the relation from that person and the mapped kind it points to.
     */
    public function up(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->string('owner_node_id')->nullable()->after('mapping');
            $table->string('owner_relation')->nullable()->after('owner_node_id');
            $table->string('owner_label')->nullable()->after('owner_relation');
        });
    }

    /**
     * Drop the owner of a batch.
     */
    public function down(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->dropColumn(['owner_node_id', 'owner_relation', 'owner_label']);
        });
    }
};
