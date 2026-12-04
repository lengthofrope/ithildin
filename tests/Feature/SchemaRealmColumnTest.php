<?php

use App\Realms\RealmColumnAudit;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('finds no realm-scoped table without a realm_id foreign key in the live schema', function () {
    expect(app(RealmColumnAudit::class)->violations())->toBe([]);
});

it('flags a table without a realm_id column', function () {
    Schema::create('audit_without_realm', function (Blueprint $table) {
        $table->id();
    });

    expect(app(RealmColumnAudit::class)->violations())->toBe(['audit_without_realm']);
});

it('flags a nullable realm_id', function () {
    Schema::create('audit_nullable_realm', function (Blueprint $table) {
        $table->id();
        $table->foreignId('realm_id')->nullable()->constrained();
    });

    expect(app(RealmColumnAudit::class)->violations())->toBe(['audit_nullable_realm']);
});

it('flags a realm_id without a foreign key to realms', function () {
    Schema::create('audit_no_foreign_key', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('realm_id');
    });

    expect(app(RealmColumnAudit::class)->violations())->toBe(['audit_no_foreign_key']);
});

it('accepts a non-null realm_id with a foreign key to realms', function () {
    Schema::create('audit_scoped', function (Blueprint $table) {
        $table->id();
        $table->foreignId('realm_id')->constrained();
    });

    expect(app(RealmColumnAudit::class)->violations())->toBe([]);
});

it('ignores tables on the global allowlist', function () {
    config(['ithildin.global_tables' => [...config('ithildin.global_tables'), 'audit_global']]);

    Schema::create('audit_global', function (Blueprint $table) {
        $table->id();
    });

    expect(app(RealmColumnAudit::class)->violations())->toBe([]);
});
