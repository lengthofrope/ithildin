<?php

namespace App\Http\Controllers\Graph;

use App\Graph\GraphWriteRefused;
use App\Graph\NodeMerge;
use App\Http\Controllers\Controller;
use App\Realms\ActiveRealmResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The merge action of the active realm: folds the submitted node into the node of the route, for realm admins and global admins; a refusal goes back with its reason.
 */
class NodeMergeController extends Controller
{
    /**
     * @param NodeMerge $merge merges two nodes with provenance kept
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     */
    public function __construct(
        private readonly NodeMerge $merge,
        private readonly ActiveRealmResolver $resolver,
    ) {
    }

    /**
     * Merge the submitted node into the node of the route and go back.
     *
     * @throws AuthorizationException when there is no active realm or the user may not merge in it
     */
    public function store(Request $request, string $node): RedirectResponse
    {
        $realm = $this->resolver->resolve($request->user()) ?? throw new AuthorizationException('You may not merge nodes in this realm.');
        $this->merge->authorize($request->user(), $realm);

        $data = $request->validate(['removed' => ['required', 'string', 'max:200']]);

        try {
            $this->merge->merge($request->user(), $realm, $node, $data['removed']);
        } catch (GraphWriteRefused $refused) {
            return back()->withErrors(['removed' => $refused->getMessage()]);
        }

        return back()->with('status', __('The nodes were merged.'));
    }
}
