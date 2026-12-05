<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One run of the eval set in a realm, with the models and retrieval settings it ran with.
 */
#[Fillable([
    'realm_id',
    'embedding_model_id',
    'query_model_id',
    'k',
    'min_similarity',
    'is_baseline',
    'mode',
    'started_at',
    'finished_at',
])]
class EvalRun extends Model
{
    /**
     * The run with the id given on the command line, or null when there is none or the id is not a number.
     */
    public static function findByArgument(string $id): ?self
    {
        return ctype_digit($id) ? self::find((int) $id) : null;
    }

    /**
     * The realm the run asked its questions in.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * The model that embedded the notes and questions.
     *
     * @return BelongsTo<ProviderModel, $this>
     */
    public function embeddingModel(): BelongsTo
    {
        return $this->belongsTo(ProviderModel::class, 'embedding_model_id');
    }

    /**
     * The model that answered the questions.
     *
     * @return BelongsTo<ProviderModel, $this>
     */
    public function queryModel(): BelongsTo
    {
        return $this->belongsTo(ProviderModel::class, 'query_model_id');
    }

    /**
     * The answer stored for every question of the run.
     *
     * @return HasMany<EvalAnswer, $this>
     */
    public function answers(): HasMany
    {
        return $this->hasMany(EvalAnswer::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'k' => 'integer',
            'min_similarity' => 'float',
            'is_baseline' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
