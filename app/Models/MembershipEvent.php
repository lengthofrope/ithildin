<?php

namespace App\Models;

use App\Realms\MembershipAction;
use App\Realms\RealmRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One logged membership change: who changed whose membership in which realm, how, through which invitation, and the role before and after.
 */
#[Fillable(['realm_id', 'actor_id', 'subject_id', 'invitation_id', 'action', 'old_role', 'new_role', 'old_person_node_id', 'new_person_node_id'])]
class MembershipEvent extends Model
{
    public const UPDATED_AT = null;

    /**
     * The realm the change happened in.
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
     * The user whose membership changed, or null for an invitation to a person without a user row yet.
     *
     * @return BelongsTo<User, $this>
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_id');
    }

    /**
     * The invitation the change belongs to, or null for changes outside an invitation.
     *
     * @return BelongsTo<Invitation, $this>
     */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => MembershipAction::class,
            'old_role' => RealmRole::class,
            'new_role' => RealmRole::class,
        ];
    }
}
