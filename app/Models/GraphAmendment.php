<?php

namespace App\Models;

use App\Graph\GraphAmendmentKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One recorded graph change that is not a new fact: its realm, kind, the edge or nodes it touches, its details, who made it and the note behind it.
 */
#[Fillable(['realm_id', 'kind', 'edge_id', 'node_ids', 'payload', 'actor_id', 'source_note_id'])]
class GraphAmendment extends Model
{
    public const UPDATED_AT = null;

    /**
     * The realm whose graph the amendment changes.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * The user who made the change, or null when that user no longer exists.
     *
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * The note behind the change, or null when it has none.
     *
     * @return BelongsTo<Note, $this>
     */
    public function sourceNote(): BelongsTo
    {
        return $this->belongsTo(Note::class, 'source_note_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => GraphAmendmentKind::class,
            'node_ids' => 'array',
            'payload' => 'array',
        ];
    }
}
