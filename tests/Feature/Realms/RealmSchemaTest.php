<?php

use Illuminate\Database\Migrations\Migration;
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
        'name' => $username,
        'username' => $username,
        'password' => 'hash',
    ]);
}

/**
 * Load the migration that adds member names, relations and last activity.
 */
function memberDetailsMigration(): Migration
{
    return require database_path('migrations/2026_12_04_600000_add_member_details_to_users_and_memberships.php');
}

/**
 * Return every row of a table as arrays, ordered by id.
 *
 * @return list<array<string, mixed>>
 */
function tableRows(string $table): array
{
    return DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();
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

it('keeps existing users, memberships and notes when adding member details, naming users after their username', function () {
    $migration = memberDetailsMigration();
    $migration->down();

    $admin = DB::table('users')->insertGetId(['username' => 'bas', 'password' => 'hash-1', 'is_global_admin' => true]);
    $member = DB::table('users')->insertGetId(['username' => 'sam', 'password' => 'hash-2']);
    $realm = insertRealm('Family');
    DB::table('users')->where('id', $admin)->update(['active_realm_id' => $realm]);
    DB::table('realm_memberships')->insert([
        ['user_id' => $admin, 'realm_id' => $realm, 'role' => 'realm_admin', 'is_default' => true],
        ['user_id' => $member, 'realm_id' => $realm, 'role' => 'reader_all', 'is_default' => true],
    ]);
    DB::table('notes')->insert([
        'id' => '0193a5a0-0000-7000-8000-000000000001',
        'realm_id' => $realm,
        'author_id' => $member,
        'text' => 'Sam likes jazz.',
        'visibility' => 'private',
        'origin' => 'capture',
    ]);
    $users = tableRows('users');
    $memberships = tableRows('realm_memberships');
    $notes = tableRows('notes');

    $migration->up();

    expect(tableRows('users'))->toBe(array_map(
        fn (array $user) => [...$user, 'name' => $user['username'], 'last_active_at' => null],
        $users,
    ))
        ->and(tableRows('realm_memberships'))->toBe(array_map(fn (array $row) => [...$row, 'relation' => null], $memberships))
        ->and(tableRows('notes'))->toBe($notes);
});

it('requires a name for every user', function () {
    expect(fn () => DB::table('users')->insert(['username' => 'bas', 'password' => 'hash']))
        ->toThrow(QueryException::class);
});

it('stores a subject-only member with a name but no username or password', function () {
    $id = DB::table('users')->insertGetId(['name' => 'Grandma Ann']);
    DB::table('users')->insert(['name' => 'Uncle Tom']);

    $user = DB::table('users')->find($id);

    expect($user->username)->toBeNull()
        ->and($user->password)->toBeNull()
        ->and($user->last_active_at)->toBeNull();
});

it('defaults the relation of a membership to null', function () {
    insertMembership(insertUser('bas'), insertRealm('Family'));

    expect(DB::table('realm_memberships')->value('relation'))->toBeNull();
});

it('keeps a membership event when its actor is deleted, clearing the actor', function () {
    $actor = insertUser('bas');
    $subject = insertUser('sam');
    $realm = insertRealm('Family');
    DB::table('membership_events')->insert([
        'realm_id' => $realm,
        'actor_id' => $actor,
        'subject_id' => $subject,
        'action' => 'role_changed',
        'old_role' => 'reader_all',
        'new_role' => 'contributor',
    ]);

    DB::table('users')->where('id', $actor)->delete();

    $event = DB::table('membership_events')->first();

    expect($event->actor_id)->toBeNull()
        ->and($event->subject_id)->toBe($subject)
        ->and($event->created_at)->not->toBeNull();
});

it('removes the membership events of a deleted realm', function () {
    $realm = insertRealm('Family');
    DB::table('membership_events')->insert([
        'realm_id' => $realm,
        'actor_id' => insertUser('bas'),
        'subject_id' => insertUser('sam'),
        'action' => 'removed',
        'old_role' => 'contributor',
    ]);

    DB::table('realms')->where('id', $realm)->delete();

    expect(DB::table('membership_events')->count())->toBe(0);
});
