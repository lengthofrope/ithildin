<?php

namespace App\Models;

use Database\Factories\RealmFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A partition of the knowledge graph with its own members.
 */
#[Fillable(['name'])]
class Realm extends Model
{
    /** @use HasFactory<RealmFactory> */
    use HasFactory;

    /**
     * The memberships that grant users access to this realm.
     *
     * @return HasMany<RealmMembership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(RealmMembership::class);
    }

    /**
     * The notes of this realm.
     *
     * @return HasMany<Note, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(Note::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'local_models_only' => 'boolean',
        ];
    }
}
