<?php

namespace App\Models;

use App\ModelProviders\EmbeddingSwitchStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A realm's move from one embeddings model to another, with its progress; the realm keeps searching the old model until the switch is done.
 */
#[Fillable([
    'realm_id',
    'from_provider_model_id',
    'to_provider_model_id',
    'status',
    'total',
    'embedded',
    'failed',
    'error',
    'actor_id',
    'started_at',
    'finished_at',
])]
class EmbeddingSwitch extends Model
{
    protected $attributes = [
        'status' => 'queued',
        'total' => 0,
        'embedded' => 0,
        'failed' => 0,
    ];

    /**
     * The realm whose notes are re-embedded.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * The model the realm used when the switch started, if it had one.
     *
     * @return BelongsTo<ProviderModel, $this>
     */
    public function fromModel(): BelongsTo
    {
        return $this->belongsTo(ProviderModel::class, 'from_provider_model_id');
    }

    /**
     * The model the realm moves to.
     *
     * @return BelongsTo<ProviderModel, $this>
     */
    public function toModel(): BelongsTo
    {
        return $this->belongsTo(ProviderModel::class, 'to_provider_model_id');
    }

    /**
     * The admin who started the switch.
     *
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * Limit the query to queued and running switches.
     *
     * @param Builder<EmbeddingSwitch> $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', EmbeddingSwitchStatus::openValues());
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => EmbeddingSwitchStatus::class,
            'total' => 'integer',
            'embedded' => 'integer',
            'failed' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
