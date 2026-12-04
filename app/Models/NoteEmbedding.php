<?php

namespace App\Models;

use App\Notes\EmbeddingStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The embedding status of one note, kept apart so the note itself stays immutable.
 */
#[Fillable(['note_id', 'realm_id', 'status', 'provider_model_id', 'attempts', 'error', 'embedded_at'])]
class NoteEmbedding extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'note_id';

    protected $keyType = 'string';

    /**
     * The note this row tracks.
     *
     * @return BelongsTo<Note, $this>
     */
    public function note(): BelongsTo
    {
        return $this->belongsTo(Note::class);
    }

    /**
     * The model that produced the stored vectors.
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
            'status' => EmbeddingStatus::class,
            'attempts' => 'integer',
            'embedded_at' => 'datetime',
        ];
    }
}
