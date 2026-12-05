<?php

namespace App\Http\Controllers;

use App\Discovery\DiscoveryOverview;
use App\Realms\ActiveRealmResolver;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The Discovery page: every cluster and suggestion of the active realm that the user may see.
 */
class DiscoveryController extends Controller
{
    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param DiscoveryOverview $overview the visible suggestions and clusters
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly DiscoveryOverview $overview,
    ) {
    }

    /**
     * Show the visible clusters and suggestions of the active realm.
     */
    public function show(Request $request): View
    {
        $realm = $this->resolver->resolve($request->user());

        return view('discovery.show', [
            'realm' => $realm,
            'discovery' => $realm ? $this->overview->for($request->user(), $realm) : ['suggestions' => [], 'clusters' => [], 'computedAt' => null],
        ]);
    }
}
