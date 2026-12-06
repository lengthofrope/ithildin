<?php

namespace App\Models;

use App\Imports\ImportBatchStatus;
use App\Imports\Suggestion\MappingSuggestionStatus;
use App\Notes\NoteVisibility;
use Database\Factories\ImportBatchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One uploaded file on its way into the graph.
 */
class ImportBatch extends Model
{
    /** @use HasFactory<ImportBatchFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * The realm the batch is imported into.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * The user who uploaded the file.
     *
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploader_id');
    }

    /**
     * The preset applied to the batch, if any.
     *
     * @return BelongsTo<ImportPreset, $this>
     */
    public function preset(): BelongsTo
    {
        return $this->belongsTo(ImportPreset::class, 'import_preset_id');
    }

    /**
     * The rows of the picked sheet.
     *
     * @return HasMany<ImportRow, $this>
     */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ImportBatchStatus::class,
            'visibility' => NoteVisibility::class,
            'counts' => 'array',
            'mapping' => 'array',
            'mapping_suggestion' => 'array',
            'mapping_suggestion_status' => MappingSuggestionStatus::class,
        ];
    }
}
