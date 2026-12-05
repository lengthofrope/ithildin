<?php

namespace App\Querying;

use App\Models\Realm;
use App\Models\User;
use App\Querying\Tools\FindEntity;
use App\Querying\Tools\SearchNotes;

/**
 * Search without any chat model: the entities find_entity matches and the notes search_notes finds, so search keeps working when the query model is down.
 */
class PlainSearch
{
    /**
     * @param FindEntity $findEntity entity lookup by name or alias
     * @param SearchNotes $searchNotes hybrid note search, fulltext only when embeddings fail
     */
    public function __construct(private readonly FindEntity $findEntity, private readonly SearchNotes $searchNotes)
    {
    }

    /**
     * The entities and notes the user may see in the realm that match the text.
     *
     * @return array{entities: list<array{id: string, label: string, name: string|null, origin: string}>, notes: list<array{id: string, excerpt: string, created_at: string}>}
     */
    public function search(User $user, Realm $realm, string $text): array
    {
        $context = new ToolContext($user, $realm);

        return [
            'entities' => $this->findEntity->run($context, ['name' => $text])->nodes,
            'notes' => $this->searchNotes->run($context, ['query' => $text])->notes,
        ];
    }
}
