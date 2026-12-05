<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add member names named after the existing usernames, allow subject-only members without credentials, and add last activity and the membership relation.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('name')->nullable()->after('id');
            $table->timestamp('last_active_at')->nullable();
        });

        DB::table('users')->update(['name' => DB::raw('username')]);

        Schema::table('users', function (Blueprint $table) {
            $table->string('name')->nullable(false)->change();
            $table->string('username')->nullable()->change();
            $table->string('password')->nullable()->change();
        });

        Schema::table('realm_memberships', function (Blueprint $table) {
            $table->string('relation')->nullable();
        });
    }

    /**
     * Drop the member details and require credentials again; fails while subject-only members exist.
     */
    public function down(): void
    {
        Schema::table('realm_memberships', function (Blueprint $table) {
            $table->dropColumn('relation');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('username')->nullable(false)->change();
            $table->string('password')->nullable(false)->change();
            $table->dropColumn(['name', 'last_active_at']);
        });
    }
};
