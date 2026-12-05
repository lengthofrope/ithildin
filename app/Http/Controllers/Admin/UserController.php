<?php

namespace App\Http\Controllers\Admin;

use App\Graph\PeopleDirectory;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\MembershipEvent;
use App\Realms\ActiveRealmResolver;
use App\Realms\MemberDirectory;
use App\Realms\RealmAccess;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Users and roles screen for the active realm.
 */
class UserController extends Controller
{
    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the single rule for who may manage members
     * @param MemberDirectory $directory builds the members list
     * @param PeopleDirectory $people the people a member row may link to
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly MemberDirectory $directory,
        private readonly PeopleDirectory $people,
    ) {
    }

    /**
     * Show the screen to a global admin or the realm admin of the active realm.
     *
     * @throws AuthorizationException when the user may not manage the active realm's members
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $realm = $this->resolver->resolve($user);

        if ($realm === null || ! $this->access->mayManageMembers($user, $realm)) {
            throw new AuthorizationException('Only an admin of the active realm can manage its users.');
        }

        return view('admin.users.index', [
            'realm' => $realm,
            'members' => $this->directory->members($user, $realm),
            'people' => $this->people->people($user, $realm),
            'roles' => RealmRole::cases(),
            'events' => MembershipEvent::with(['actor', 'subject', 'invitation'])
                ->where('realm_id', $realm->id)->latest()->latest('id')->limit(10)->get(),
            'invitations' => Invitation::pending()->where('realm_id', $realm->id)->orderBy('expires_at')->get(),
        ]);
    }
}
