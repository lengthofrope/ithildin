<?php

namespace App\View\Composers;

use App\Extraction\ReviewQueue;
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
     * @param ReviewQueue $queue the extractions the user may review
     */
    public function __construct(
        private readonly Guard $auth,
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly ReviewQueue $queue,
    ) {
    }

    /**
     * Bind whether the Users and roles item is shown (global admins and realm admins of the active realm) whether the Import item is shown (everyone who may write in it) and how many extractions wait for the user's review; nothing without a realm.
     */
    public function compose(View $view): void
    {
        $user = $this->auth->user();
        $realm = $user === null ? null : $this->resolver->resolve($user);

        $view->with('mayManageMembers', $realm !== null && $this->access->mayManageMembers($user, $realm));
        $view->with('openReviews', $realm === null ? 0 : $this->queue->count($user, $realm));
        $view->with('mayImport', $realm !== null && $this->access->mayWrite($user, $realm));
    }
}
