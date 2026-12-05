<?php

namespace App\Models;

use App\Extraction\OntologyTypeProposalStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A node label or relationship type the model proposed that is not in the ontology yet.
 */
class OntologyTypeProposal extends Model
{
    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * The realm the type was first proposed in.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * The extraction that first proposed the type.
     *
     * @return BelongsTo<Extraction, $this>
     */
    public function extraction(): BelongsTo
    {
        return $this->belongsTo(Extraction::class);
    }

    /**
     * The admin who decided on the proposal.
     *
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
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
        return [
            'status' => OntologyTypeProposalStatus::class,
            'decided_at' => 'datetime',
        ];
    }
}
