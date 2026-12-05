<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A node of a realm that was merged away: every write naming its id lands on the node it was merged into.
 */
#[Fillable(['realm_id', 'from_id', 'to_id', 'amendment_id'])]
class NodeRedirect extends Model
{
    public const UPDATED_AT = null;

    /**
     * The realm of both nodes.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * The amendment that merged the node.
     *
     * @return BelongsTo<GraphAmendment, $this>
     */
    public function amendment(): BelongsTo
    {
        return $this->belongsTo(GraphAmendment::class, 'amendment_id');
    }
}
