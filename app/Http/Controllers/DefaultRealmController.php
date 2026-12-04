<?php

namespace App\Http\Controllers;

use App\Models\Realm;
use App\Realms\MembershipManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sets the signed-in user's own default realm among their memberships.
 */
class DefaultRealmController extends Controller
{
    /**
     * @param MembershipManager $memberships moves the default atomically
     */
    public function __construct(private readonly MembershipManager $memberships)
    {
    }

    /**
     * Make the posted realm the user's default and go back; a realm without membership answers 403.
     *
     * @throws AuthorizationException when the user is not a member of the realm
     */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(['realm_id' => ['required', 'integer', 'exists:realms,id']]);

        try {
            $this->memberships->setDefault($request->user(), Realm::findOrFail($data['realm_id']));
        } catch (ModelNotFoundException) {
            throw new AuthorizationException('You are not a member of this realm.');
        }

        return redirect()->back()->with('status', 'default-realm-set');
    }
}
