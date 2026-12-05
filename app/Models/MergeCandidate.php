<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Two nodes of one label in a realm that the duplicate check found to share a normalised name or an alias, waiting for a realm admin or global admin to merge or dismiss them; the first node survives a merge.
 */
#[Fillable(['realm_id', 'node_a_id', 'node_b_id', 'label', 'name_a', 'name_b', 'reason', 'status', 'decided_by', 'decided_at'])]
class MergeCandidate extends Model
{
    public const OPEN = 'open';

    public const DISMISSED = 'dismissed';

    public const MERGED = 'merged';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => self::OPEN];

    /**
     * The realm both nodes belong to.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * The admin who decided, or null while open or when that user no longer exists.
     *
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['decided_at' => 'immutable_datetime'];
    }
}
