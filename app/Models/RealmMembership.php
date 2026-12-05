<?php

namespace App\Models;

use App\Realms\RealmRole;
use Database\Factories\RealmMembershipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The role a user holds in a realm, how they relate to it, and whether that realm is the user's default.
 */
#[Fillable(['user_id', 'realm_id', 'role', 'is_default', 'relation', 'person_node_id'])]
class RealmMembership extends Model
{
    /** @use HasFactory<RealmMembershipFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => RealmRole::class,
            'is_default' => 'boolean',
        ];
    }

    /**
     * The member.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The realm the membership belongs to.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }
}
