<?php

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;

dataset('role matrix', [
    'reader_own' => [RealmRole::ReaderOwn, false, ['own shared', 'own private']],
    'reader_all' => [RealmRole::ReaderAll, false, ['own shared', 'own private', 'others shared']],
    'contributor' => [RealmRole::Contributor, false, ['own shared', 'own private', 'others shared']],
    'realm_admin' => [RealmRole::RealmAdmin, false, ['own shared', 'own private', 'others shared', 'others private']],
    'global admin with a reader_own membership' => [RealmRole::ReaderOwn, true, ['own shared', 'own private', 'others shared', 'others private']],
    'global admin without membership' => [null, true, ['own shared', 'own private', 'others shared', 'others private']],
    'non-member' => [null, false, []],
]);

/**
 * A caller with the given role in a realm, and one note of each kind of the role matrix keyed by kind. The caller is
 * realm admin of the other realm and authors its note, so only the realm condition can hide it.
 *
 * @return array{user: User, realm: Realm, notes: array<string, Note>}
 */
function roleMatrixScene(?RealmRole $role, bool $globalAdmin): array
{
    $realm = Realm::factory()->create();
    $otherRealm = Realm::factory()->create();
    $me = User::factory()->create(['is_global_admin' => $globalAdmin]);
    $other = User::factory()->create();
    if ($role !== null) {
        app(MembershipManager::class)->add($me, $realm, $role);
    }
    app(MembershipManager::class)->add($me, $otherRealm, RealmRole::RealmAdmin);

    return ['user' => $me, 'realm' => $realm, 'notes' => [
        'own shared' => Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $me->id]),
        'own private' => Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $me->id]),
        'others shared' => Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $other->id]),
        'others private' => Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $other->id]),
        'other realm' => Note::factory()->create(['realm_id' => $otherRealm->id, 'author_id' => $me->id]),
    ]];
}

/**
 * Translate note ids into their role matrix kinds, sorted.
 *
 * @param array<string, Note> $notes
 * @param list<string> $ids
 * @return list<string>
 */
function roleMatrixKinds(array $notes, array $ids): array
{
    $kinds = collect($notes)->mapWithKeys(fn (Note $note, string $kind) => [$note->id => $kind]);

    return collect($ids)->map(fn (string $id) => $kinds[$id])->sort()->values()->all();
}
