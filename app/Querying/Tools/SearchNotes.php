<?php

namespace App\Querying\Tools;

use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\Models\Note;
use App\Permissions\PermissionFilter;
use App\Querying\AgentTool;
use App\Querying\ToolArguments;
use App\Querying\ToolContext;
use App\Querying\ToolResult;
use App\Retrieval\NoteFulltextSearch;
use App\Retrieval\NoteHit;
use App\Retrieval\NoteSearch;
use App\Retrieval\ReciprocalRankFusion;
use Illuminate\Support\Collection;

/**
 * Hybrid note search for the query model: the exact-cosine and fulltext rankings of the notes the caller may see, merged by
 * reciprocal rank fusion (ADR-022); when the question cannot be embedded the fulltext ranking stands alone.
 */
final class SearchNotes implements AgentTool
{
    public const EXCERPT_CHARS = 300;

    private const FULLTEXT_ONLY = 'Vector search was unavailable; these are fulltext matches only.';

    /**
     * @param NoteSearch $vector the exact-cosine ranking over permitted chunks
     * @param NoteFulltextSearch $fulltext the fulltext ranking over permitted notes
     * @param PermissionFilter $permissions the single rule for which notes a user may see
     */
    public function __construct(
        private readonly NoteSearch $vector,
        private readonly NoteFulltextSearch $fulltext,
        private readonly PermissionFilter $permissions,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'search_notes';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return 'Search the notes by meaning and by words and get the best matching notes with an excerpt and their date. Use it for fuzzy recall of what was written.';
    }

    /**
     * {@inheritDoc}
     */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'What to look for, in plain words; put a phrase in double quotes to match it exactly.'],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function run(ToolContext $context, array $arguments): ToolResult
    {
        $invalid = ToolArguments::validate($this->parameters(), $arguments);

        if ($invalid !== null) {
            return $invalid;
        }

        $k = (int) config('ithildin.retrieval.top_k');
        $hits = $this->vectorHits($context, $arguments['query'], $k);
        $ranked = ReciprocalRankFusion::merge([
            array_keys($hits ?? []),
            $this->fulltext->search($context->user, $context->realm, $arguments['query'], $k),
        ]);
        $notes = $this->visibleNotes($context, array_column($ranked, 'id'))
            ->take($k)
            ->map(fn (Note $note): array => $this->item($note, $hits[$note->id] ?? null))
            ->values()
            ->all();

        $note = $hits === null ? ['note' => self::FULLTEXT_ONLY] : [];

        return ToolResult::data([...$note, 'notes' => $notes], notes: $notes);
    }

    /**
     * The vector hits keyed by note id, best first, or null when the question cannot be embedded.
     *
     * @return array<string, NoteHit>|null
     */
    private function vectorHits(ToolContext $context, string $query, int $k): ?array
    {
        try {
            $hits = $this->vector->search($context->user, $context->realm, $query, $k);
        } catch (ModelCallFailed|ModelNotConfigured|ModelCapabilityMissing) {
            return null;
        }

        $keyed = [];

        foreach ($hits as $hit) {
            $keyed[$hit->noteId] = $hit;
        }

        return $keyed;
    }

    /**
     * The notes with the ids that the caller may see, in the order of the ids; stale ids (a vector chunk of a withdrawn note
     * or of a note no longer visible) are dropped here, before the ranking is cut at top_k.
     *
     * @param list<string> $ids
     * @return Collection<int, Note>
     */
    private function visibleNotes(ToolContext $context, array $ids): Collection
    {
        $notes = $this->permissions->notes($context->user, $context->realm)->whereIn('notes.id', $ids)->get()->keyBy('id');

        return collect($ids)->filter(fn (string $id): bool => $notes->has($id))->map(fn (string $id): Note => $notes[$id]);
    }

    /**
     * The citable shape of a note: id, excerpt (the best chunk of a vector hit, else the start of the text) and creation date.
     *
     * @return array{id: string, excerpt: string, created_at: string}
     */
    private function item(Note $note, ?NoteHit $hit): array
    {
        $text = $hit === null ? $note->text : mb_substr($note->text, $hit->chunkStart, $hit->chunkLength);
        $excerpt = mb_strlen($text) > self::EXCERPT_CHARS ? mb_substr($text, 0, self::EXCERPT_CHARS).'…' : $text;

        return ['id' => $note->id, 'excerpt' => $excerpt, 'created_at' => $note->created_at->toIso8601String()];
    }
}
