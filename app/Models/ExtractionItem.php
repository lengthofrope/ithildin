<?php

namespace App\Models;

use App\Extraction\ExtractionItemStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One proposed node or edge of an extraction, with the reviewer's decision.
 */
class ExtractionItem extends Model
{
    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * The extraction the item was proposed by.
     *
     * @return BelongsTo<Extraction, $this>
     */
    public function extraction(): BelongsTo
    {
        return $this->belongsTo(Extraction::class);
    }

    /**
     * The realm the item belongs to.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * The reviewer who decided on the item.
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
            'status' => ExtractionItemStatus::class,
            'proposal' => 'array',
            'edited' => 'array',
            'suggested_match' => 'array',
            'options' => 'array',
            'closes' => 'array',
            'confidence' => 'float',
            'duplicate_of_existing' => 'boolean',
            'decided_at' => 'datetime',
        ];
    }
}
