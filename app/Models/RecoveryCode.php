<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The hash of one unused recovery code; the row is deleted when the code is used or regenerated.
 */
#[Fillable(['user_id', 'code_hash'])]
#[Hidden(['code_hash'])]
class RecoveryCode extends Model
{
    /**
     * The user the recovery code belongs to.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
