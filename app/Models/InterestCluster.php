<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A group of people in a realm with interests they share, as the discovery job computed it: the members (`id`, `name`), the
 * interests linked to at least two members (`id`, `label`, `name`) and the ids of the edges from members to those interests.
 */
#[Fillable(['realm_id', 'members', 'interests', 'basis_edge_ids', 'computed_at'])]
class InterestCluster extends Model
{
    /**
     * The realm the cluster was computed for.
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
        return [
            'members' => 'array',
            'interests' => 'array',
            'basis_edge_ids' => 'array',
            'computed_at' => 'datetime',
        ];
    }
}
