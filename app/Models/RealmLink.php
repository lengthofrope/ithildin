<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A link between two realms in id order, made by a global admin: while it is active, reviewed SAME_AS edges may join nodes of the two realms.
 */
#[Fillable(['realm_a_id', 'realm_b_id', 'linked_by', 'linked_at', 'unlinked_by', 'unlinked_at'])]
class RealmLink extends Model
{
    public $timestamps = false;

    /**
     * The realm with the lower id.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realmA(): BelongsTo
    {
        return $this->belongsTo(Realm::class, 'realm_a_id');
    }

    /**
     * The realm with the higher id.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realmB(): BelongsTo
    {
        return $this->belongsTo(Realm::class, 'realm_b_id');
    }

    /**
     * The global admin who linked the realms, or null when that user no longer exists.
     *
     * @return BelongsTo<User, $this>
     */
    public function linkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'linked_by');
    }

    /**
     * The global admin who unlinked the realms, or null while the link is active.
     *
     * @return BelongsTo<User, $this>
     */
    public function unlinkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unlinked_by');
    }

    /**
     * The SAME_AS proposals the link raised.
     *
     * @return HasMany<SameAsProposal, $this>
     */
    public function proposals(): HasMany
    {
        return $this->hasMany(SameAsProposal::class);
    }

    /**
     * Whether the realms are still linked.
     */
    public function isActive(): bool
    {
        return $this->unlinked_at === null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'linked_at' => 'immutable_datetime',
            'unlinked_at' => 'immutable_datetime',
        ];
    }
}
