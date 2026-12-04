<?php

namespace App\Models;

use App\Realms\MembershipAction;
use App\Realms\RealmRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One logged membership change: who changed whose membership in which realm, how, and the role before and after.
 */
#[Fillable(['realm_id', 'actor_id', 'subject_id', 'action', 'old_role', 'new_role'])]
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
     * The user whose membership changed.
     *
     * @return BelongsTo<User, $this>
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_id');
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
