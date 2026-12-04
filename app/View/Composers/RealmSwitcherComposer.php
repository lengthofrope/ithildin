<?php

namespace App\View\Composers;

use App\Realms\AccessibleRealms;
use App\Realms\ActiveRealmResolver;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\View\View;

/**
 * Supplies the realm switcher in the app shell with the signed-in user's realms and active realm.
 */
class RealmSwitcherComposer
{
    /**
     * @param Guard $auth the current authentication guard
     * @param AccessibleRealms $realms the realms the user may switch to
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     */
    public function __construct(
        private readonly Guard $auth,
        private readonly AccessibleRealms $realms,
        private readonly ActiveRealmResolver $resolver,
    ) {
    }

    /**
     * Bind the realms and the active realm id; nothing is bound for a guest.
     */
    public function compose(View $view): void
    {
        $user = $this->auth->user();

        if ($user === null) {
            return;
        }

        $view->with([
            'switchableRealms' => $this->realms->for($user),
            'activeRealmId' => $this->resolver->resolve($user)?->id,
        ]);
    }
}
