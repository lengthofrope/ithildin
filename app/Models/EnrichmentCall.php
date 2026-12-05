<?php

namespace App\Models;

use App\Enrichment\EnrichmentSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One request enrichment sent to an external source: for which realm, which lookup, how long it took and how it ended; never the key or headers.
 */
#[Fillable([
    'realm_id',
    'source',
    'operation',
    'external_id',
    'status_code',
    'duration_ms',
    'succeeded',
    'error_class',
    'error_message',
])]
class EnrichmentCall extends Model
{
    public const UPDATED_AT = null;

    /**
     * The realm the request was sent for.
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
            'status_code' => 'integer',
            'duration_ms' => 'integer',
            'succeeded' => 'boolean',
        ];
    }
}
