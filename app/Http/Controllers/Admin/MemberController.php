<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\ActiveRealmResolver;
use App\Realms\MemberAdministration;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Users and roles screen actions on members of the active realm: change a role, remove, add a subject-only member.
 */
class MemberController extends Controller
{
    use ResolvesManagedRealm;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm being administered
     * @param MemberAdministration $administration authorises and logs every member change
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly MemberAdministration $administration,
    ) {
    }

    /**
     * Give a member of the active realm another role and/or change the person node they are linked to:
     * a node id links, `new` creates a person named after the member, an empty value removes the link.
     *
     * @throws AuthorizationException when the user may not change this member's membership
     */
    public function update(Request $request, User $member): RedirectResponse
    {
        $realm = $this->managedRealm($request, $this->resolver);
        $data = $request->validate([
            'role' => ['sometimes', 'required', Rule::enum(RealmRole::class)],
            'person' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        if (isset($data['role'])) {
            $this->administration->changeRole($request->user(), $member, $realm, RealmRole::from($data['role']));

            return redirect()->route('admin.users.index')->with('status', 'role-changed');
        }

        if (! array_key_exists('person', $data)) {
            return redirect()->route('admin.users.index');
        }

        try {
            $this->changePerson($request->user(), $realm->memberships()->where('user_id', $member->id)->firstOrFail(), $data['person']);
        } catch (ValidationException $exception) {
            return redirect()->route('admin.users.index')->withErrors($exception->errors(), "person-{$member->id}");
        }

        return redirect()->route('admin.users.index')->with('status', 'person-linked');
    }

    /**
     * Ask for confirmation before removing a member of the active realm.
     *
     * @throws AuthorizationException when the user may not remove this member
     */
    public function confirmRemoval(Request $request, User $member): View
    {
        $realm = $this->managedRealm($request, $this->resolver);

        if (! $this->administration->mayChange($request->user(), $member, $realm)) {
            throw new AuthorizationException('You may not remove this member.');
        }

        abort_unless($realm->memberships()->where('user_id', $member->id)->exists(), 404);

        return view('admin.users.confirm-removal', ['realm' => $realm, 'member' => $member]);
    }

    /**
     * Remove a member from the active realm.
     *
     * @throws AuthorizationException when the user may not remove this member
     */
    public function destroy(Request $request, User $member): RedirectResponse
    {
        $this->administration->remove($request->user(), $member, $this->managedRealm($request, $this->resolver));

        return redirect()->route('admin.users.index')->with('status', 'member-removed');
    }

    /**
     * Add a person without a login to the active realm.
     *
     * @throws AuthorizationException when the user may not manage the realm's members
     */
    public function store(Request $request): RedirectResponse
    {
        $realm = $this->managedRealm($request, $this->resolver);
        $data = $request->validateWithBag('addPerson', ['name' => ['required', 'string', 'max:255'], 'relation' => ['nullable', 'string', 'max:255']]);

        $this->administration->addSubject($request->user(), $realm, $data['name'], $data['relation'] ?? null);

        return redirect()->route('admin.users.index')->with('status', 'person-added');
    }

    /**
     * Link, create or remove the person node of a membership from the picker's value.
     *
     * @throws ValidationException when the chosen node cannot be linked
     */
    private function changePerson(User $actor, RealmMembership $membership, ?string $choice): void
    {
        if ($choice === 'new') {
            $this->administration->createAndLinkPerson($actor, $membership);

            return;
        }

        $this->administration->linkPerson($actor, $membership, $choice === '' ? null : $choice);
    }
}
