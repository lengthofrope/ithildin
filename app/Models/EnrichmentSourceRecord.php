<?php

namespace App\Models;

use App\Enrichment\EnrichmentSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The stored settings of one enrichment source: its switch and its encrypted key.
 */
#[Table('enrichment_sources')]
#[Fillable(['source', 'enabled', 'api_key'])]
#[Hidden(['api_key'])]
class EnrichmentSourceRecord extends Model
{
    /**
     * Whether a key is stored.
     */
    public function hasKey(): bool
    {
        return is_string($this->api_key) && $this->api_key !== '';
    }

    /**
     * The key for display: dots plus its last four characters, only dots for a key of eight characters or less, null without a key.
     */
    public function maskedKey(): ?string
    {
        if (! $this->hasKey()) {
            return null;
        }

        return '••••'.(mb_strlen($this->api_key) > 8 ? mb_substr($this->api_key, -4) : '');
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
            'enabled' => 'boolean',
            'api_key' => 'encrypted',
        ];
    }
}
