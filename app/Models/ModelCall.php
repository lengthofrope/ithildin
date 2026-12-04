<?php

namespace App\Models;

use App\ModelProviders\ModelRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One logged call to a model: who it was for, which provider and model answered, how long it took and how it ended.
 */
#[Fillable([
    'realm_id',
    'role',
    'operation',
    'model_provider_id',
    'provider_model_id',
    'duration_ms',
    'succeeded',
    'error_class',
    'error_message',
])]
class ModelCall extends Model
{
    public const UPDATED_AT = null;

    /**
     * The provider that was called.
     *
     * @return BelongsTo<ModelProvider, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(ModelProvider::class, 'model_provider_id');
    }

    /**
     * The model that was called.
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
            'role' => ModelRole::class,
            'duration_ms' => 'integer',
            'succeeded' => 'boolean',
        ];
    }
}
