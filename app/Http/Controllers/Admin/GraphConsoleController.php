<?php

namespace App\Http\Controllers\Admin;

use App\Graph\CypherRefused;
use App\Graph\ReadOnlyCypher;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Read-only Cypher console for global admins (ADR-012, ADR-013).
 */
class GraphConsoleController extends Controller
{
    /**
     * @param ReadOnlyCypher $cypher runs the queries without ever changing the graph
     */
    public function __construct(private readonly ReadOnlyCypher $cypher)
    {
    }

    /**
     * Show the empty query form.
     *
     * @throws AuthorizationException when the user is not a global admin
     */
    public function show(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.graph.index', ['query' => '', 'result' => null, 'error' => null]);
    }

    /**
     * Run the query and show its rows or the reason it was refused.
     *
     * @throws AuthorizationException when the user is not a global admin
     */
    public function run(Request $request): View
    {
        $this->authorizeAdmin($request);

        $query = $request->validate(['query' => ['required', 'string', 'max:5000']])['query'];
        $result = null;
        $error = null;

        try {
            $result = $this->cypher->run($query);
        } catch (CypherRefused $e) {
            $error = $e->getMessage();
        }

        return view('admin.graph.index', ['query' => $query, 'result' => $result, 'error' => $error]);
    }

    /**
     * Only global admins may use the console.
     *
     * @throws AuthorizationException
     */
    private function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->is_global_admin) {
            throw new AuthorizationException('Only a global admin can use the graph console.');
        }
    }
}
