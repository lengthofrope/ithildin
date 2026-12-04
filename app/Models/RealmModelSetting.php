<?php

namespace App\Models;

use App\ModelProviders\ModelRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A realm's own choice of model for a role, overriding the role default.
 */
#[Fillable(['realm_id', 'role', 'provider_model_id'])]
class RealmModelSetting extends Model
{
    /**
     * The realm that overrides the role default.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * The model that serves the role in the realm.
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
