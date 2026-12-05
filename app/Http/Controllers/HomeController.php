<?php

namespace App\Http\Controllers;

use App\Notes\NoteCapture;
use App\Permissions\PermissionFilter;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The home page: the capture form and the newest notes of the active realm.
 */
class HomeController extends Controller
{
    private const RECENT_NOTES = 5;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param PermissionFilter $filter the single rule for which notes a user may see
     * @param RealmAccess $access the single rule for whether a user may write in a realm
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly PermissionFilter $filter,
        private readonly RealmAccess $access,
    ) {
    }

    /**
     * Show the home page; a guest, a user without a realm and a reader get no capture form.
     */
    public function show(Request $request): View
    {
        $user = $request->user();
        $realm = $user ? $this->resolver->resolve($user) : null;

        return view('home', [
            'realm' => $realm,
            'canCapture' => $realm && $this->access->mayWrite($user, $realm),
            'maxLength' => NoteCapture::MAX_LENGTH,
            'notes' => $realm
                ? $this->filter->notes($user, $realm)->with(['author', 'embedding'])->latest('created_at')->limit(self::RECENT_NOTES)->get()
                : collect(),
        ]);
    }
}
