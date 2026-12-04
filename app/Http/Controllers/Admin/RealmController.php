<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Realms\AccessibleRealms;
use App\Realms\RealmManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Realm admin: lists, creates and renames realms for global admins.
 */
class RealmController extends Controller
{
    private const CREATE_ERROR_BAG = 'createRealm';

    private const RENAME_ERROR_BAG_PREFIX = 'renameRealm';

    /**
     * @param RealmManager $realms creates and renames realms and enforces the global admin rule
     * @param AccessibleRealms $accessible the realms to list
     */
    public function __construct(
        private readonly RealmManager $realms,
        private readonly AccessibleRealms $accessible,
    ) {
    }

    /**
     * Show every realm with the signed-in admin's default marked.
     *
     * @throws AuthorizationException when the user is not a global admin
     */
    public function index(Request $request): View
    {
        $user = $request->user();

        if (! $user->is_global_admin) {
            throw new AuthorizationException('Only a global admin can manage realms.');
        }

        return view('admin.realms.index', [
            'realms' => $this->accessible->for($user),
            'defaultRealmId' => RealmMembership::where('user_id', $user->id)->where('is_default', true)->value('realm_id'),
            'memberRealmIds' => RealmMembership::where('user_id', $user->id)->pluck('realm_id')->all(),
            'createErrorBag' => self::CREATE_ERROR_BAG,
            'renameErrorBagPrefix' => self::RENAME_ERROR_BAG_PREFIX,
        ]);
    }

    /**
     * Create a realm named in the request.
     */
    public function store(Request $request): RedirectResponse
    {
        try {
            $this->realms->create($request->user(), (string) $request->input('name'));
        } catch (ValidationException $exception) {
            throw $exception->errorBag(self::CREATE_ERROR_BAG);
        }

        return redirect()->route('admin.realms.index')->with('status', 'realm-created');
    }

    /**
     * Rename a realm.
     */
    public function update(Request $request, Realm $realm): RedirectResponse
    {
        try {
            $this->realms->rename($request->user(), $realm, (string) $request->input('name'));
        } catch (ValidationException $exception) {
            throw $exception->errorBag(self::RENAME_ERROR_BAG_PREFIX.$realm->id);
        }

        return redirect()->route('admin.realms.index')->with('status', 'realm-renamed');
    }
}
