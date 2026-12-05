<?php

namespace App\Http\Controllers;

use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\Realm;
use App\Querying\AgentAnswerer;
use App\Querying\AskHistory;
use App\Realms\ActiveRealmResolver;
use App\Retrieval\CouldNotAnswer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The Ask screen: a question about the active realm, answered by the agent with the session's earlier turns, its citations and how it knew.
 */
class AskController extends Controller
{
    public const MAX_QUESTION_LENGTH = 2000;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param AgentAnswerer $answerer answers through the agent loop or the fixed fallback pipeline
     * @param ModelClientFactory $models the single entry point for model clients
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly AgentAnswerer $answerer,
        private readonly ModelClientFactory $models,
    ) {
    }

    /**
     * Show the history of the active realm and the question form.
     */
    public function show(Request $request): View
    {
        $realm = $this->resolver->resolve($request->user());

        return view('ask.show', $this->screen($request, $realm) + ['question' => '', 'failed' => false]);
    }

    /**
     * Answer the question and add the turn to the history; a failed answer is shown as "could not answer", never stored as an uncited answer.
     */
    public function store(Request $request): View
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:'.self::MAX_QUESTION_LENGTH],
        ]);

        $user = $request->user();
        $realm = $this->resolver->resolve($user);
        abort_if($realm === null, 403);

        $history = new AskHistory($request->session());
        $failed = false;

        try {
            $history->record($realm, $data['question'], $this->answerer->ask($user, $realm, $data['question'], $history->forAgent($realm)));
        } catch (CouldNotAnswer) {
            $failed = true;
        }

        return view('ask.show', $this->screen($request, $realm) + ['question' => $failed ? $data['question'] : '', 'failed' => $failed]);
    }

    /**
     * Empty the history of the active realm.
     */
    public function clear(Request $request): RedirectResponse
    {
        $realm = $this->resolver->resolve($request->user());

        if ($realm !== null) {
            (new AskHistory($request->session()))->clear($realm);
        }

        return redirect()->route('ask.show');
    }

    /**
     * The realm, the data location of its query model and the history, for the page.
     *
     * @return array{realm: ?Realm, location: ?string, turns: list<array<string, mixed>>}
     */
    private function screen(Request $request, ?Realm $realm): array
    {
        return [
            'realm' => $realm,
            'location' => $realm ? $this->location($realm) : null,
            'turns' => $realm ? (new AskHistory($request->session()))->turns($realm) : [],
        ];
    }

    /**
     * Where the realm's query model runs, or null when it has none.
     */
    private function location(Realm $realm): ?string
    {
        try {
            return $this->models->chat(ModelRole::Query, $realm)->model()->provider->data_location->value;
        } catch (ModelNotConfigured|ModelCapabilityMissing) {
            return null;
        }
    }
}
