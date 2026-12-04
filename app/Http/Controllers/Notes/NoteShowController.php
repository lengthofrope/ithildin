<?php

namespace App\Http\Controllers\Notes;

use App\Http\Controllers\Controller;
use App\Permissions\PermissionFilter;
use App\Realms\ActiveRealmResolver;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Shows one note of the active realm, only when the permission filter lets the user see it.
 */
class NoteShowController extends Controller
{
    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param PermissionFilter $filter the single rule for which notes a user may see
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly PermissionFilter $filter,
    ) {
    }

    /**
     * Show the note, or answer 404 when it is missing, in another realm or hidden from the user.
     */
    public function show(Request $request, string $note): View
    {
        $user = $request->user();
        $realm = $this->resolver->resolve($user);

        abort_if($realm === null, 404);

        return view('notes.show', [
            'realm' => $realm,
            'note' => $this->filter->notes($user, $realm)->with('author')->findOrFail($note),
        ]);
    }
}
