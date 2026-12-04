<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create realms, their memberships and the users' active realm.
     */
    public function up(): void
    {
        Schema::create('realms', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('active_realm_id')->nullable()->constrained('realms')->nullOnDelete();
        });

        Schema::create('realm_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('realm_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'realm_id']);
        });

        DB::statement('CREATE UNIQUE INDEX realm_memberships_one_default_per_user ON realm_memberships (user_id) WHERE is_default');
    }

    /**
     * Drop the realm tables and the users' active realm.
     */
    public function down(): void
    {
        Schema::dropIfExists('realm_memberships');

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('active_realm_id');
        });

        Schema::dropIfExists('realms');
    }
};
