<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Insert a user row and return its id.
 */
function insertUser(string $username): int
{
    return DB::table('users')->insertGetId([
        'username' => $username,
        'password' => 'hash',
    ]);
}

/**
 * Insert a realm row and return its id.
 */
function insertRealm(string $name): int
{
    return DB::table('realms')->insertGetId(['name' => $name]);
}

/**
 * Insert a membership row.
 */
function insertMembership(int $userId, int $realmId, bool $isDefault = false): void
{
    DB::table('realm_memberships')->insert([
        'user_id' => $userId,
        'realm_id' => $realmId,
        'role' => 'contributor',
        'is_default' => $isDefault,
    ]);
}

it('rejects a duplicate username', function () {
    insertUser('bas');

    expect(fn () => insertUser('bas'))->toThrow(QueryException::class);
});

it('rejects a duplicate realm name', function () {
    insertRealm('Family');

    expect(fn () => insertRealm('Family'))->toThrow(QueryException::class);
});

it('defaults the global admin flag to false and the TOTP columns to null', function () {
    $user = DB::table('users')->find(insertUser('bas'));

    expect((bool) $user->is_global_admin)->toBeFalse()
        ->and($user->active_realm_id)->toBeNull()
        ->and($user->totp_secret)->toBeNull()
        ->and($user->totp_confirmed_at)->toBeNull()
        ->and($user->totp_last_used_step)->toBeNull();
});

it('rejects a second membership of the same user in the same realm', function () {
    $user = insertUser('bas');
    $realm = insertRealm('Family');
    insertMembership($user, $realm);

    expect(fn () => insertMembership($user, $realm))->toThrow(QueryException::class);
});

it('rejects a second default membership for one user', function () {
    $user = insertUser('bas');
    insertMembership($user, insertRealm('Family'), true);

    expect(fn () => insertMembership($user, insertRealm('Work'), true))->toThrow(QueryException::class);
});

it('allows many non-default memberships and one default per user', function () {
    $first = insertUser('bas');
    $second = insertUser('sam');
    $family = insertRealm('Family');
    $work = insertRealm('Work');

    insertMembership($first, $family, true);
    insertMembership($first, $work);
    insertMembership($second, $family, true);

    expect(DB::table('realm_memberships')->count())->toBe(3);
});

it('removes memberships when the realm is deleted and clears a dangling active realm', function () {
    $user = insertUser('bas');
    $realm = insertRealm('Family');
    insertMembership($user, $realm, true);
    DB::table('users')->where('id', $user)->update(['active_realm_id' => $realm]);

    DB::table('realms')->where('id', $realm)->delete();

    expect(DB::table('realm_memberships')->count())->toBe(0)
        ->and(DB::table('users')->find($user)->active_realm_id)->toBeNull();
});
