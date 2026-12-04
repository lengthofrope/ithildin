<?php

namespace App\Http\Controllers;

use App\Models\Realm;
use App\Realms\ActiveRealmSwitcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Switches the signed-in user's active realm from the realm switcher in the app shell.
 */
class RealmSwitchController extends Controller
{
    /**
     * @param ActiveRealmSwitcher $switcher persists the active realm
     */
    public function __construct(private readonly ActiveRealmSwitcher $switcher)
    {
    }

    /**
     * Switch to the posted realm and go back; a realm the user may not be in answers 403 through the switcher.
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['realm_id' => ['required', 'integer', 'exists:realms,id']]);

        $this->switcher->switch($request->user(), Realm::findOrFail($data['realm_id']));

        return redirect()->back();
    }
}
