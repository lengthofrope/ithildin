<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Let a membership point at the person node that describes the member and log the node before and after each change.
     */
    public function up(): void
    {
        Schema::table('realm_memberships', function (Blueprint $table) {
            $table->string('person_node_id')->nullable()->after('relation');
            $table->unique(['realm_id', 'person_node_id']);
        });

        Schema::table('membership_events', function (Blueprint $table) {
            $table->string('old_person_node_id')->nullable()->after('new_role');
            $table->string('new_person_node_id')->nullable()->after('old_person_node_id');
        });
    }

    /**
     * Drop the person links.
     */
    public function down(): void
    {
        Schema::table('membership_events', function (Blueprint $table) {
            $table->dropColumn(['old_person_node_id', 'new_person_node_id']);
        });

        Schema::table('realm_memberships', function (Blueprint $table) {
            $table->dropUnique(['realm_id', 'person_node_id']);
            $table->dropColumn('person_node_id');
        });
    }
};
