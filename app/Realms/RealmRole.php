<?php

namespace App\Realms;

/**
 * The roles a user can hold within a realm.
 */
enum RealmRole: string
{
    case ReaderOwn = 'reader_own';
    case ReaderAll = 'reader_all';
    case Contributor = 'contributor';
    case RealmAdmin = 'realm_admin';
}
