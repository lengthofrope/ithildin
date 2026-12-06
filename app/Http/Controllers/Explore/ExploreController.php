<?php

namespace App\Http\Controllers\Explore;

use App\Graph\NodeSearch;
use App\Http\Controllers\Controller;
use App\Models\Realm;
use App\Querying\GraphView;
use App\Realms\ActiveRealmResolver;
use App\Realms\PersonLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The graph page and its three JSON reads (neighbourhood, overview, search) for every member of the active realm.
 */
class ExploreController extends Controller
{
    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param GraphView $view the permission-filtered reads of the graph
     * @param NodeSearch $search finds nodes of any label by name or alias
     * @param PersonLinks $people the person node linked to a member
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly GraphView $view,
        private readonly NodeSearch $search,
        private readonly PersonLinks $people,
    ) {
    }

    /**
     * Show the page, started at the requested node or the linked person; 404 for a node the user may not see.
     */
    public function show(Request $request): View
    {
        $realm = $this->realm($request);
        $requested = $request->query('node');
        $slice = null;

        if (is_string($requested) && $requested !== '') {
            $slice = $this->view->neighbourhood($request->user(), $realm, $requested);
            abort_if($slice === null, 404);
        } else {
            $linked = $this->people->personOf($request->user(), $realm);
            $slice = $linked === null ? null : $this->view->neighbourhood($request->user(), $realm, $linked);
        }

        return view('explore.show', [
            'realm' => $realm,
            'start' => $slice?->node,
            'nodes' => $slice?->nodes ?? [],
            'edges' => $slice?->edges ?? [],
            'cut' => $slice?->cut ?? false,
        ]);
    }

    /**
     * The neighbourhood of a visible node as JSON; 404 otherwise.
     */
    public function neighbourhood(Request $request, string $node): JsonResponse
    {
        $slice = $this->view->neighbourhood($request->user(), $this->realm($request), $node);
        abort_if($slice === null, 404);

        return response()->json($slice->toArray());
    }

    /**
     * The overview of the active realm as JSON.
     */
    public function overview(Request $request): JsonResponse
    {
        return response()->json($this->view->overview($request->user(), $this->realm($request))->toArray());
    }

    /**
     * The visible nodes of any label whose name or alias matches what was typed.
     */
    public function search(Request $request): JsonResponse
    {
        $realm = $this->realm($request);
        $data = $request->validate(['q' => ['nullable', 'string', 'max:200']]);
        $found = $this->search->anyLabel($request->user(), $realm, (string) ($data['q'] ?? ''));

        return response()->json(['nodes' => array_map(fn (array $node) => [
            'id' => $node['id'],
            'label' => $node['label'],
            'name' => $node['name'],
        ], $found)]);
    }

    /**
     * The active realm of the signed-in user; 404 without one.
     */
    private function realm(Request $request): Realm
    {
        $realm = $this->resolver->resolve($request->user());
        abort_if($realm === null, 404);

        return $realm;
    }
}
