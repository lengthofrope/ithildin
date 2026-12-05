<?php

namespace App\Models;

use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One enrichment of one entity from one source and external id; its stored result is the source of the enrichment facts, like an import row.
 */
#[Fillable([
    'realm_id',
    'node_id',
    'label',
    'source',
    'external_id',
    'status',
    'reason',
    'attempts',
    'requested_by',
    'result',
    'dropped',
    'written_at',
    'removed_at',
    'removed_by',
])]
class Enrichment extends Model
{
    /**
     * The storage format of its dates, with microseconds to match the timestamp(6) column of when it was first written.
     *
     * @var string
     */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * The attribute defaults of a new enrichment.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'queued',
        'attempts' => 0,
    ];

    /**
     * The realm the enriched entity belongs to.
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
            'source' => EnrichmentSource::class,
            'status' => EnrichmentStatus::class,
            'attempts' => 'integer',
            'result' => 'array',
            'dropped' => 'array',
            'written_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
        ];
    }
}
