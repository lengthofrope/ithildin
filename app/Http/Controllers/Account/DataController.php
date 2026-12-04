<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Models\RealmMembership;
use App\Permissions\PermissionFilter;
use App\Realms\ActiveRealmResolver;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Shows Account › Data: the notes the signed-in user authored, per realm they are a member of.
 */
class DataController extends Controller
{
    /**
     * @param PermissionFilter $filter the single rule for which notes a user may see
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     */
    public function __construct(
        private readonly PermissionFilter $filter,
        private readonly ActiveRealmResolver $resolver,
    ) {
    }

    /**
     * Show the authored notes of the signed-in user, grouped by each realm they are still a member of.
     */
    public function show(Request $request): View
    {
        $user = $request->user();
        $memberships = RealmMembership::with('realm')
            ->where('user_id', $user->id)
            ->get()
            ->sortBy(fn (RealmMembership $membership) => $membership->realm->name)
            ->values();

        return view('account.data', [
            'activeRealmId' => $this->resolver->resolve($user)?->id,
            'sections' => $memberships->map(fn (RealmMembership $membership) => [
                'realm' => $membership->realm,
                'notes' => $this->filter->notes($user, $membership->realm)
                    ->where('author_id', $user->id)
                    ->with(['author', 'embedding'])
                    ->latest('created_at')
                    ->get(),
            ]),
        ]);
    }
}
