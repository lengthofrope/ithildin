<?php

namespace App\Http\Controllers;

use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Realms\ActiveRealmResolver;
use App\Retrieval\Answer;
use App\Retrieval\CouldNotAnswer;
use App\Retrieval\RagAnswerer;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The Ask screen: a question about the active realm, answered from its notes with the cited notes as sources.
 */
class AskController extends Controller
{
    public const MAX_QUESTION_LENGTH = 2000;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RagAnswerer $answerer answers a question from the retrieved notes
     * @param PermissionFilter $filter the single rule for which notes a user may see
     * @param ModelClientFactory $models the single entry point for model clients
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly RagAnswerer $answerer,
        private readonly PermissionFilter $filter,
        private readonly ModelClientFactory $models,
    ) {
    }

    /**
     * Show the empty question form.
     */
    public function show(Request $request): View
    {
        $realm = $this->resolver->resolve($request->user());

        return view('ask.show', $this->screen($realm) + ['question' => '', 'answer' => null, 'sources' => collect(), 'failed' => false]);
    }

    /**
     * Answer the question; a failed answer is shown as "could not answer", never as an uncited answer.
     */
    public function store(Request $request): View
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:'.self::MAX_QUESTION_LENGTH],
        ]);

        $user = $request->user();
        $realm = $this->resolver->resolve($user);
        abort_if($realm === null, 403);

        $answer = null;
        $failed = false;
        try {
            $answer = $this->answerer->ask($user, $realm, $data['question']);
        } catch (CouldNotAnswer) {
            $failed = true;
        }

        return view('ask.show', $this->screen($realm) + [
            'question' => $data['question'],
            'answer' => $answer,
            'sources' => $answer ? $this->sources($user, $realm, $answer) : collect(),
            'failed' => $failed,
        ]);
    }

    /**
     * The realm and the data location of its query model, for the header.
     *
     * @return array{realm: ?Realm, location: ?string}
     */
    private function screen(?Realm $realm): array
    {
        return ['realm' => $realm, 'location' => $realm ? $this->location($realm) : null];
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

    /**
     * The cited notes in citation order, read through the permission filter.
     *
     * @return \Illuminate\Support\Collection<int, Note>
     */
    private function sources(User $user, Realm $realm, Answer $answer): \Illuminate\Support\Collection
    {
        $notes = $this->filter->notes($user, $realm)->whereIn('id', $answer->citedNoteIds)->get()->keyBy('id');

        return collect($answer->citedNoteIds)->map(fn (string $id): ?Note => $notes->get($id))->filter()->values();
    }
}
