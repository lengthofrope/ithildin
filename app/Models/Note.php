<?php

namespace App\Models;

use App\Notes\EmbeddingStatus;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use Database\Factories\NoteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * An immutable free-text note: the source of truth the graph is rebuilt from.
 */
class Note extends Model
{
    /** @use HasFactory<NoteFactory> */
    use HasFactory, HasUuids;

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * Refuse every update and delete after the note was created.
     */
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Notes are immutable.'));
        static::deleting(fn () => throw new LogicException('Notes cannot be deleted.'));
    }

    /**
     * The user who wrote the note.
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * The realm the note lives in.
     *
     * @return BelongsTo<Realm, $this>
     */
    public function realm(): BelongsTo
    {
        return $this->belongsTo(Realm::class);
    }

    /**
     * The embedding status row; a note without one counts as pending.
     *
     * @return HasOne<NoteEmbedding, $this>
     */
    public function embedding(): HasOne
    {
        return $this->hasOne(NoteEmbedding::class);
    }

    /**
     * The embedding status of the note, pending while no row exists.
     */
    public function embeddingStatus(): EmbeddingStatus
    {
        return $this->embedding?->status ?? EmbeddingStatus::Pending;
    }

    /**
     * Order newest first; the time-ordered UUID breaks ties between notes created in the same second.
     *
     * @param Builder<Note> $query
     */
    public function scopeNewestFirst(Builder $query): void
    {
        $query->latest('created_at')->latest('id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'visibility' => NoteVisibility::class,
            'origin' => NoteOrigin::class,
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
