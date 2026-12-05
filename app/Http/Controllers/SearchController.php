<?php

namespace App\Http\Controllers;

use App\Querying\PlainSearch;
use App\Realms\ActiveRealmResolver;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Plain search of the active realm: matching entities and notes, without any chat model.
 */
class SearchController extends Controller
{
    public const MAX_QUERY_LENGTH = 500;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param PlainSearch $search entity and note lookup without a chat model
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly PlainSearch $search,
    ) {
    }

    /**
     * Show the search box and, with a query, the matches.
     */
    public function show(Request $request): View
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:'.self::MAX_QUERY_LENGTH]]);
        $query = trim($data['q'] ?? '');
        $realm = $this->resolver->resolve($request->user());

        return view('search.show', [
            'realm' => $realm,
            'query' => $query,
            'results' => $realm !== null && $query !== '' ? $this->search->search($request->user(), $realm, $query) : null,
        ]);
    }
}
