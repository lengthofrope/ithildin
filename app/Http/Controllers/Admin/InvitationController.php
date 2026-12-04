<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Invitations\Invitations;
use App\Models\Invitation;
use App\Models\User;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Users and roles screen actions on invitations to the active realm: create, invite a subject-only member, revoke.
 */
class InvitationController extends Controller
{
    use ResolvesManagedRealm;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm being administered
     * @param Invitations $invitations authorises and stores invitations
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly Invitations $invitations,
    ) {
    }

    /**
     * Invite a new person to the active realm and show the link once.
     *
     * @throws AuthorizationException when the user may not invite to the realm
     */
    public function store(Request $request): RedirectResponse
    {
        $realm = $this->managedRealm($request, $this->resolver);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'relation' => ['nullable', 'string', 'max:255'],
            'role' => ['required', Rule::enum(RealmRole::class)],
        ]);

        $token = $this->invitations->create($request->user(), $realm, RealmRole::from($data['role']), $data['name'], $data['relation'] ?? null);

        return $this->shown($token);
    }

    /**
     * Invite a subject-only member of the active realm to sign in and show the link once.
     *
     * @throws AuthorizationException when the user may not invite to the realm, or the member already has a login
     */
    public function storeForSubject(Request $request, User $member): RedirectResponse
    {
        $realm = $this->managedRealm($request, $this->resolver);
        $role = $request->validate(['role' => ['required', Rule::enum(RealmRole::class)]])['role'];

        $token = $this->invitations->createForSubject($request->user(), $member, $realm, RealmRole::from($role));

        return $this->shown($token);
    }

    /**
     * Revoke a pending invitation.
     *
     * @throws AuthorizationException when the user may not manage the invitation's realm
     */
    public function destroy(Request $request, Invitation $invitation): RedirectResponse
    {
        $this->invitations->revoke($request->user(), $invitation);

        return redirect()->route('admin.users.index');
    }

    /**
     * Back to the screen with the plain link flashed for one request.
     */
    private function shown(string $token): RedirectResponse
    {
        return redirect()->route('admin.users.index')->with('invitationLink', route('invitations.show', $token));
    }
}
