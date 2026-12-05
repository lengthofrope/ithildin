<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One provider test or tokens-per-second measurement: a call made for the admin, outside any realm.
 */
#[Fillable([
    'model_provider_id',
    'provider_model_id',
    'kind',
    'succeeded',
    'message',
    'duration_ms',
    'tokens_per_second',
])]
class ProviderCheck extends Model
{
    public const UPDATED_AT = null;

    public const KIND_TEST = 'test';

    public const KIND_TOKENS_PER_SECOND = 'tokens_per_second';

    /**
     * The provider that was checked.
     *
     * @return BelongsTo<ModelProvider, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(ModelProvider::class, 'model_provider_id');
    }

    /**
     * The model the check called, if any.
     *
     * @return BelongsTo<ProviderModel, $this>
     */
    public function providerModel(): BelongsTo
    {
        return $this->belongsTo(ProviderModel::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'succeeded' => 'boolean',
            'duration_ms' => 'integer',
            'tokens_per_second' => 'float',
        ];
    }
}
