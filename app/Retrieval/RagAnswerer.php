<?php

namespace App\Retrieval;

use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;

/**
 * Answers a question from the notes retrieved for it, citing only those notes.
 */
class RagAnswerer
{
    private const SYSTEM_PROMPT = <<<'PROMPT'
        You answer questions using only the notes below. Each note starts with its id in square brackets.
        A note whose id is followed by "(excerpt)" is only part of that note; cite it by its id like any other note.
        If the notes do not contain the answer, say so. Do not use any other knowledge.
        Reply with JSON: "answer" holds the answer, "cited_note_ids" the ids of the notes the answer is based on.

        %s
        PROMPT;

    private const FORMAT = [
        'type' => 'object',
        'properties' => [
            'answer' => ['type' => 'string', 'minLength' => 1],
            'cited_note_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'required' => ['answer', 'cited_note_ids'],
    ];

    /**
     * @param NoteSearch $search Finds the notes closest to the question.
     * @param PermissionFilter $permissions The single rule for which notes a user may see.
     * @param ModelClientFactory $models The single entry point for model clients.
     */
    public function __construct(
        private readonly NoteSearch $search,
        private readonly PermissionFilter $permissions,
        private readonly ModelClientFactory $models,
    ) {
    }

    /**
     * Retrieve the notes for the question, send only those (read through the permission filter and fitted into the query model's context budget) to the realm's query model and keep only the citations among them; with no visible note above the threshold, answer "no matching notes" without calling the query model.
     *
     * @throws CouldNotAnswer when the realm has no usable embeddings or query model, the question cannot be embedded, the query model cannot be called or it replies without a usable answer
     */
    public function ask(User $user, Realm $realm, string $question): Answer
    {
        try {
            return $this->answer($user, $realm, $question);
        } catch (ModelCallFailed|ModelNotConfigured|ModelCapabilityMissing $failure) {
            throw CouldNotAnswer::callFailed($failure);
        }
    }

    /**
     * Retrieve, filter and ask as described on ask(), letting a missing model or a failed model call through.
     *
     * @throws ModelNotConfigured when the realm has no embeddings or query model
     * @throws ModelCapabilityMissing when the resolved model lacks the role's capability
     * @throws ModelCallFailed when a model call before the chat call fails
     * @throws CouldNotAnswer when the chat call fails, carrying the fitted hits, or the query model replies without a usable answer
     */
    private function answer(User $user, Realm $realm, string $question): Answer
    {
        $hits = $this->search->search($user, $realm, $question);
        $notes = $this->permissions->notes($user, $realm)
            ->whereIn('id', array_map(fn (NoteHit $hit): string => $hit->noteId, $hits))
            ->get()
            ->keyBy('id');
        $hits = array_values(array_filter($hits, fn (NoteHit $hit): bool => $notes->has($hit->noteId)));
        if ($hits === []) {
            return Answer::noMatchingNotes();
        }

        $client = $this->models->chat(ModelRole::Query, $realm);
        ['context' => $context, 'hits' => $hits] = $this->budget($client->model())->withoutQuestion($question)->fit($hits, $notes->all());
        $ids = array_map(fn (NoteHit $hit): string => $hit->noteId, $hits);

        try {
            $raw = $client->chat([
                ['role' => 'system', 'content' => sprintf(self::SYSTEM_PROMPT, $context)],
                ['role' => 'user', 'content' => $question],
            ], self::FORMAT);
        } catch (ModelCallFailed $failure) {
            throw CouldNotAnswer::callFailed($failure, $hits);
        }
        $reply = $this->reply($raw, $hits);

        return new Answer(
            $reply['answer'],
            $this->citations($reply['cited_note_ids'], $ids),
            $hits,
        );
    }

    /**
     * Map the cited ids onto the retrieved ids, ignoring surrounding whitespace, surrounding square brackets and case; unretrieved ids are dropped and each note is cited once, in citation order.
     *
     * @param list<string> $cited The ids as the query model wrote them.
     * @param list<string> $retrieved The ids of the notes the query model was sent.
     * @return list<string>
     */
    private function citations(array $cited, array $retrieved): array
    {
        $byKey = array_combine(array_map(mb_strtolower(...), $retrieved), $retrieved);
        $citations = [];
        foreach ($cited as $id) {
            $key = mb_strtolower(trim(preg_replace('/^\s*\[(.*)\]\s*$/s', '$1', $id)));
            if (isset($byKey[$key])) {
                $citations[$byKey[$key]] = true;
            }
        }

        return array_keys($citations);
    }

    /**
     * Decode the query model's reply, accepting only a non-blank answer string and a list of cited id strings.
     *
     * @param string $raw The query model's reply.
     * @param list<NoteHit> $hits The notes the query model was sent, kept on the failure.
     * @return array{answer: string, cited_note_ids: list<string>}
     *
     * @throws CouldNotAnswer when the reply is not that JSON object
     */
    private function reply(string $raw, array $hits): array
    {
        $reply = json_decode($raw, true);
        $valid = is_array($reply)
            && is_string($reply['answer'] ?? null)
            && trim($reply['answer']) !== ''
            && is_array($reply['cited_note_ids'] ?? null)
            && array_is_list($reply['cited_note_ids'])
            && array_filter($reply['cited_note_ids'], fn (mixed $id): bool => ! is_string($id)) === [];
        if (! $valid) {
            throw CouldNotAnswer::malformedReply($raw, $hits);
        }

        return $reply;
    }

    /**
     * The character budget for the notes from the query model's context size, or the configured fallback when the model has none or one of zero or less.
     */
    private function budget(ProviderModel $model): ContextBudget
    {
        $tokens = $model->context_size;

        return ContextBudget::forContextSize($tokens !== null && $tokens > 0 ? $tokens : (int) config('ithildin.retrieval.fallback_context_size'));
    }
}
