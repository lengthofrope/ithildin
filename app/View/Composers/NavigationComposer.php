<?php

namespace App\View\Composers;

use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\View\View;

/**
 * Tells the main navigation whether the signed-in user may manage the members of their active realm.
 */
class NavigationComposer
{
    /**
     * @param Guard $auth the current authentication guard
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may manage which realm
     */
    public function __construct(
        private readonly Guard $auth,
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
    ) {
    }

    /**
     * Bind whether the Users and roles item is shown: global admins and realm admins of the active realm.
     */
    public function compose(View $view): void
    {
        $user = $this->auth->user();
        $realm = $user === null ? null : $this->resolver->resolve($user);

        $view->with('mayManageMembers', $user !== null && ($user->is_global_admin || ($realm !== null && $this->access->mayManageMembers($user, $realm))));
    }
}
