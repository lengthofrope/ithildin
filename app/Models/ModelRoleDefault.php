<?php

namespace App\Models;

use App\ModelProviders\ModelRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The model that serves a role in every realm without its own override.
 */
#[Fillable(['role', 'provider_model_id'])]
class ModelRoleDefault extends Model
{
    /**
     * The model that serves the role.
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
        ];
    }
}
