<?php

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
