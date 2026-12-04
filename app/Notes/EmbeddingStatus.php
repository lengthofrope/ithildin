<?php

namespace App\Notes;

/**
 * Where a note stands on its way into the searchable graph.
 */
enum EmbeddingStatus: string
{
    case Pending = 'pending';
    case Embedded = 'embedded';
    case Failed = 'failed';

    /**
     * The label shown to users: a note is Embedding until it is Searchable, or Failed.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Embedding'),
            self::Embedded => __('Searchable'),
            self::Failed => __('Failed'),
        };
    }
}
