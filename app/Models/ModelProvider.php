<?php

namespace App\Models;

use App\ModelProviders\DataLocation;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A model service the application can call, talked to through one of the drivers.
 */
#[Fillable(['name', 'driver', 'base_url', 'api_key', 'enabled', 'data_location', 'forwards_upstream'])]
#[Hidden(['api_key'])]
class ModelProvider extends Model
{
    /**
     * The models this provider offers.
     *
     * @return HasMany<ProviderModel, $this>
     */
    public function models(): HasMany
    {
        return $this->hasMany(ProviderModel::class);
    }

    /**
     * The key for display: dots plus its last four characters, only dots for a key of eight characters or less, null without a key.
     */
    public function maskedKey(): ?string
    {
        $key = $this->api_key;

        if (! is_string($key) || $key === '') {
            return null;
        }

        return '••••'.(mb_strlen($key) > 8 ? mb_substr($key, -4) : '');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'enabled' => 'boolean',
            'forwards_upstream' => 'boolean',
            'data_location' => DataLocation::class,
        ];
    }
}
