<?php

namespace App\Models;

use App\Extraction\ExtractionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One extraction run of a note: the proposals the model made, waiting for review.
 */
class Extraction extends Model
{
    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * The note the extraction was run on.
     *
     * @return BelongsTo<Note, $this>
     */
    public function note(): BelongsTo
    {
        return $this->belongsTo(Note::class);
    }

    /**
     * The realm the extraction belongs to.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * The proposed nodes and edges.
     *
     * @return HasMany<ExtractionItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ExtractionItem::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ExtractionStatus::class,
            'report' => 'array',
        ];
    }
}
