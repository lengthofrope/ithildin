<?php

namespace App\Models;

use App\ModelProviders\ModelCapability;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A model offered by a provider, with its capabilities and the prefixes an embedding model expects.
 */
#[Fillable([
    'model_provider_id',
    'name',
    'embeddings',
    'dimensions',
    'structured_output',
    'tool_calling',
    'context_size',
    'document_prefix',
    'query_prefix',
])]
class ProviderModel extends Model
{
    /**
     * The provider that offers this model.
     *
     * @return BelongsTo<ModelProvider, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(ModelProvider::class, 'model_provider_id');
    }

    /**
     * Whether the model has the given capability.
     */
    public function hasCapability(ModelCapability $capability): bool
    {
        return (bool) $this->getAttribute($capability->value);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'embeddings' => 'boolean',
            'dimensions' => 'integer',
            'structured_output' => 'boolean',
            'tool_calling' => 'boolean',
            'context_size' => 'integer',
        ];
    }
}
