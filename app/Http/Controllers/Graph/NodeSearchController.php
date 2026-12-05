<?php

namespace App\Http\Controllers\Graph;

use App\Graph\NodeSearch;
use App\Graph\Ontology;
use App\Http\Controllers\Controller;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Answers the node pickers: the visible nodes of a label in the active realm that match what the writer typed.
 */
class NodeSearchController extends Controller
{
    use ResolvesWritableRealm;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may write in which realm
     * @param NodeSearch $search finds the nodes
     * @param Ontology $ontology the only reader of the ontology config
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly NodeSearch $search,
        private readonly Ontology $ontology,
    ) {
    }

    /**
     * Return up to twenty matching nodes as JSON.
     *
     * @throws AuthorizationException when the user may not write in the active realm
     */
    public function index(Request $request): JsonResponse
    {
        $realm = $this->writableRealm($request, $this->resolver, $this->access);
        $data = $request->validate([
            'label' => ['required', 'string', Rule::in($this->ontology->labels())],
            'q' => ['nullable', 'string', 'max:200'],
        ]);

        return response()->json(['nodes' => $this->search->search($request->user(), $realm, $data['label'], (string) ($data['q'] ?? ''))]);
    }
}
