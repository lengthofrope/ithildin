<?php

namespace App\Models;

use App\Realms\RealmRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single-use invitation to a realm with a role, identified by the SHA-256 hash of its token; optionally gives credentials to an existing subject-only member.
 */
#[Fillable([
    'realm_id', 'role', 'name', 'relation', 'subject_id', 'inviter_id',
    'token_hash', 'expires_at', 'accepted_at', 'accepted_by_id', 'revoked_at',
])]
#[Hidden(['token_hash'])]
class Invitation extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => RealmRole::class,
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Whether the invitation can still be accepted: not accepted, not revoked and not yet expired.
     */
    public function isUsable(): bool
    {
        return $this->accepted_at === null
            && $this->revoked_at === null
            && $this->expires_at->isFuture();
    }

    /**
     * Limit to invitations that can still be accepted; a subject invitation counts only while its subject has no credentials and still belongs to the realm.
     *
     * @param Builder<Invitation> $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->where(function (Builder $query): void {
                $query->whereNull('subject_id')->orWhereExists(function ($subquery): void {
                    $subquery->selectRaw('1')
                        ->from('users')
                        ->join('realm_memberships', 'realm_memberships.user_id', '=', 'users.id')
                        ->whereColumn('users.id', 'invitations.subject_id')
                        ->whereColumn('realm_memberships.realm_id', 'invitations.realm_id')
                        ->whereNull('users.username')
                        ->whereNull('users.password');
                });
            });
    }

    /**
     * The realm the invitation is for.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * The subject-only member the invitation gives credentials to, or null for a new person.
     *
     * @return BelongsTo<User, $this>
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_id');
    }

    /**
     * The user who created the invitation, or null when that user no longer exists.
     *
     * @return BelongsTo<User, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inviter_id');
    }

    /**
     * The user who accepted the invitation, or null while it is open or when that user no longer exists.
     *
     * @return BelongsTo<User, $this>
     */
    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by_id');
    }
}
