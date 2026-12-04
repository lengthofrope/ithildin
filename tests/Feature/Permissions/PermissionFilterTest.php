<?php

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * The ids of the notes the user may see in the realm.
 *
 * @return list<string>
 */
function visibleNoteIds(User $user, Realm $realm): array
{
    return app(PermissionFilter::class)->notes($user, $realm)->pluck('id')->sort()->values()->all();
}

it('returns shared notes and the own private notes of a member', function () {
    $realm = Realm::factory()->create();
    $me = User::factory()->create();
    $other = User::factory()->create();
    app(MembershipManager::class)->add($me, $realm, RealmRole::Contributor);
    $shared = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $other->id]);
    $mine = Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $me->id]);
    Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $other->id]);

    expect(visibleNoteIds($me, $realm))->toBe(collect([$shared->id, $mine->id])->sort()->values()->all());
});

it('returns nothing for a realm the user may not be in', function () {
    $realm = Realm::factory()->create();
    Note::factory()->create(['realm_id' => $realm->id]);

    expect(visibleNoteIds(User::factory()->create(), $realm))->toBe([]);
});

it('never returns notes of another realm', function () {
    $realm = Realm::factory()->create();
    $me = User::factory()->create();
    app(MembershipManager::class)->add($me, $realm, RealmRole::Contributor);
    Note::factory()->create(['realm_id' => Realm::factory()->create()->id]);

    expect(visibleNoteIds($me, $realm))->toBe([]);
});

it('shows a global admin every note of the realm, private included', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->globalAdmin()->create();
    $a = Note::factory()->private()->create(['realm_id' => $realm->id]);
    $b = Note::factory()->create(['realm_id' => $realm->id]);
    Note::factory()->create();

    expect(visibleNoteIds($admin, $realm))->toBe(collect([$a->id, $b->id])->sort()->values()->all());
});

it('keeps constraints already on the query', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->globalAdmin()->create();
    Note::factory()->count(2)->create(['realm_id' => $realm->id]);
    $wanted = Note::factory()->create(['realm_id' => $realm->id, 'text' => 'needle']);

    $ids = app(PermissionFilter::class)->apply(Note::where('text', 'needle'), $admin, $realm)->pluck('id')->all();

    expect($ids)->toBe([$wanted->id]);
});

it('does not let an orWhere already on the query escape the realm or visibility', function () {
    $realm = Realm::factory()->create();
    $me = User::factory()->create();
    app(MembershipManager::class)->add($me, $realm, RealmRole::Contributor);
    Note::factory()->create(['realm_id' => Realm::factory()->create()->id, 'text' => 'elsewhere']);
    Note::factory()->private()->create(['realm_id' => $realm->id, 'text' => 'secret']);

    $query = Note::where('text', 'elsewhere')->orWhere('text', 'secret');
    $ids = app(PermissionFilter::class)->apply($query, $me, $realm)->pluck('id')->all();

    expect($ids)->toBe([]);
});

dataset('role matrix', [
    'reader_own' => [RealmRole::ReaderOwn, false, ['own shared', 'own private']],
    'reader_all' => [RealmRole::ReaderAll, false, ['own shared', 'own private', 'others shared']],
    'contributor' => [RealmRole::Contributor, false, ['own shared', 'own private', 'others shared']],
    'realm_admin' => [RealmRole::RealmAdmin, false, ['own shared', 'own private', 'others shared', 'others private']],
    'global admin with a reader_own membership' => [RealmRole::ReaderOwn, true, ['own shared', 'own private', 'others shared', 'others private']],
    'global admin without membership' => [null, true, ['own shared', 'own private', 'others shared', 'others private']],
    'non-member' => [null, false, []],
]);

it('returns exactly the notes the role may see in the realm', function (?RealmRole $role, bool $globalAdmin, array $expected) {
    $realm = Realm::factory()->create();
    $otherRealm = Realm::factory()->create();
    $me = User::factory()->create(['is_global_admin' => $globalAdmin]);
    $other = User::factory()->create();
    if ($role !== null) {
        app(MembershipManager::class)->add($me, $realm, $role);
    }
    app(MembershipManager::class)->add($me, $otherRealm, RealmRole::RealmAdmin);
    $notes = [
        'own shared' => Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $me->id]),
        'own private' => Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $me->id]),
        'others shared' => Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $other->id]),
        'others private' => Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $other->id]),
        'other realm' => Note::factory()->create(['realm_id' => $otherRealm->id, 'author_id' => $me->id]),
    ];
    $kinds = collect($notes)->mapWithKeys(fn (Note $note, string $kind) => [$note->id => $kind]);

    $visible = collect(visibleNoteIds($me, $realm))->map(fn (string $id) => $kinds[$id])->sort()->values()->all();

    expect($visible)->toBe(collect($expected)->sort()->values()->all());
})->with('role matrix');
