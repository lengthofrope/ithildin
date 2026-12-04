<?php

namespace App\Retrieval;

use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\Note;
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
        If the notes do not contain the answer, say so. Do not use any other knowledge.
        Reply with JSON: "answer" holds the answer, "cited_note_ids" the ids of the notes the answer is based on.

        %s
        PROMPT;

    private const FORMAT = [
        'type' => 'object',
        'properties' => [
            'answer' => ['type' => 'string'],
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
     * Retrieve the notes for the question, send only those (read through the permission filter) to the realm's query model and keep only the citations among them; with no visible note above the threshold, answer "no matching notes" without calling the query model.
     *
     * @throws ModelCallFailed when the question cannot be embedded or the query model cannot be called
     */
    public function ask(User $user, Realm $realm, string $question): Answer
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

        $ids = array_map(fn (NoteHit $hit): string => $hit->noteId, $hits);

        $reply = json_decode($this->models->chat(ModelRole::Query, $realm)->chat([
            ['role' => 'system', 'content' => sprintf(self::SYSTEM_PROMPT, $this->context($ids, $notes->all()))],
            ['role' => 'user', 'content' => $question],
        ], self::FORMAT), true);

        return new Answer(
            $reply['answer'],
            array_values(array_intersect(array_unique($reply['cited_note_ids']), $ids)),
            $hits,
        );
    }

    /**
     * The notes in retrieval order, each labelled with its id.
     *
     * @param list<string> $ids
     * @param array<string, Note> $notes
     */
    private function context(array $ids, array $notes): string
    {
        return implode("\n\n", array_map(fn (string $id): string => "[{$id}]\n{$notes[$id]->text}", $ids));
    }
}
