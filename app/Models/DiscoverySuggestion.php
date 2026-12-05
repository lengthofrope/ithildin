<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A "you might both like" suggestion in a realm: the item node suggested to the person `for_person_id` because the person `via_person_id`, who shares `score` taste neighbours with them, likes it; `basis_edge_ids` are the graph edges it rests on.
 */
#[Fillable(['realm_id', 'for_person_id', 'via_person_id', 'item_node_id', 'score', 'basis_edge_ids', 'computed_at'])]
class DiscoverySuggestion extends Model
{
    /**
     * The realm the suggestion was computed for.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['score' => 'integer', 'basis_edge_ids' => 'array', 'computed_at' => 'immutable_datetime'];
    }
}
