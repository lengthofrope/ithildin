<?php

namespace App\Querying;

use App\Models\Realm;
use App\Models\User;

/**
 * Who calls an agent tool and in which realm; every tool filters what it returns on these two.
 */
final readonly class ToolContext
{
    /**
     * @param User $user the user the question comes from
     * @param Realm $realm the realm the question is asked in
     */
    public function __construct(
        public User $user,
        public Realm $realm,
    ) {
    }
}
