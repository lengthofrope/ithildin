<?php

namespace App\Http\Controllers\Notes;

use App\Http\Controllers\Controller;
use App\Permissions\PermissionFilter;
use App\Realms\ActiveRealmResolver;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Lists every note of the active realm that the user may see, newest first.
 */
class NoteListController extends Controller
{
    private const PER_PAGE = 25;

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
     * Show a page of notes.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $realm = $this->resolver->resolve($user);

        return view('notes.index', [
            'realm' => $realm,
            'notes' => $realm
                ? $this->filter->notes($user, $realm)->with(['author', 'embedding'])->latest('created_at')->simplePaginate(self::PER_PAGE)
                : null,
        ]);
    }
}
