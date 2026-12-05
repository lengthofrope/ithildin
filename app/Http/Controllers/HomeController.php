<?php

namespace App\Http\Controllers;

use App\Discovery\DiscoveryOverview;
use App\Notes\HomeOverview;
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

    private const HIDDEN_CONNECTIONS = 3;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param PermissionFilter $filter the single rule for which notes a user may see
     * @param RealmAccess $access the single rule for whether a user may write in a realm
     * @param HomeOverview $overview the greeting, realm figures, counters and note statuses
     * @param DiscoveryOverview $discovery the suggestions and clusters the user may see
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly PermissionFilter $filter,
        private readonly RealmAccess $access,
        private readonly HomeOverview $overview,
        private readonly DiscoveryOverview $discovery,
    ) {
    }

    /**
     * Show the home page; a guest, a user without a realm and a reader get no capture form.
     */
    public function show(Request $request): View
    {
        $user = $request->user();
        $realm = $user ? $this->resolver->resolve($user) : null;

        $notes = $realm
            ? $this->filter->notes($user, $realm)->with(['author', 'embedding'])->newestFirst()->limit(self::RECENT_NOTES)->get()
            : collect();

        return view('home', [
            'realm' => $realm,
            'canCapture' => $realm && $this->access->mayWrite($user, $realm),
            'maxLength' => NoteCapture::MAX_LENGTH,
            'notes' => $notes,
            'greeting' => $user ? $this->overview->greeting().', '.$user->name : config('app.name'),
            'lede' => $realm ? $this->overview->lede($user, $realm) : null,
            'counters' => $realm ? $this->overview->counters($user, $realm) : [],
            'statuses' => $this->overview->statuses($notes),
            'discovery' => $realm && $user ? $this->discovery->for($user, $realm, self::HIDDEN_CONNECTIONS) : null,
        ]);
    }
}
