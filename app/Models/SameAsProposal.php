<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A proposed SAME_AS edge between a node of each realm of a link, with the label and names they were matched on, waiting for a global admin to approve or reject it.
 */
#[Fillable(['realm_link_id', 'node_a_id', 'node_b_id', 'label', 'name_a', 'name_b', 'status', 'decided_by', 'decided_at'])]
class SameAsProposal extends Model
{
    public const OPEN = 'open';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['status' => self::OPEN];

    /**
     * The realm link that raised the proposal.
     *
     * @return BelongsTo<RealmLink, $this>
     */
    public function link(): BelongsTo
    {
        return $this->belongsTo(RealmLink::class, 'realm_link_id');
    }

    /**
     * The global admin who decided, or null while open or when that user no longer exists.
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
