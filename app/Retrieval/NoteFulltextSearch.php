<?php

namespace App\Retrieval;

use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use Illuminate\Support\Facades\DB;

/**
 * Finds the notes whose words match a question by PostgreSQL fulltext search over the notes the permission filter allows (ADR-022).
 */
class NoteFulltextSearch
{
    private const DOCUMENT = "to_tsvector('simple', notes.text)";

    private const QUERY = "websearch_to_tsquery('simple', ?)";

    /**
     * @param PermissionFilter $permissions the single rule for which notes a user may see
     */
    public function __construct(private readonly PermissionFilter $permissions)
    {
    }

    /**
     * The ids of the visible notes in the realm that match the text read as a web search query, best `ts_rank` first, ties by id.
     *
     * @param int|null $k how many notes at most; null takes `ithildin.retrieval.top_k`
     * @return list<string>
     */
    public function search(User $user, Realm $realm, string $text, ?int $k = null): array
    {
        $rank = DB::raw(sprintf('ts_rank(%s, %s) AS fulltext_rank', self::DOCUMENT, self::QUERY));

        return $this->permissions->notes($user, $realm)
            ->select('notes.id')
            ->addSelect($rank)
            ->addBinding($text, 'select')
            ->whereRaw(sprintf('%s @@ %s', self::DOCUMENT, self::QUERY), [$text])
            ->orderByDesc('fulltext_rank')
            ->orderBy('notes.id')
            ->limit($k ?? (int) config('ithildin.retrieval.top_k'))
            ->pluck('notes.id')
            ->all();
    }
}
