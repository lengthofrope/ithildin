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

    /**
     * The role in words for screens.
     */
    public function label(): string
    {
        return match ($this) {
            self::ReaderOwn => __('Reader (own data)'),
            self::ReaderAll => __('Reader (all shared)'),
            self::Contributor => __('Contributor'),
            self::RealmAdmin => __('Realm admin'),
        };
    }
}
