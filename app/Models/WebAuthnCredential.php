<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A security key or passkey a user registered under a name of their choice, usable as the second step.
 */
#[Fillable(['user_id', 'name', 'credential_id', 'credential_source', 'sign_count', 'transports', 'aaguid', 'last_used_at'])]
#[Hidden(['credential_source'])]
class WebAuthnCredential extends Model
{
    /**
     * The table the credentials live in, spelled as the plan names it rather than derived from the class name.
     *
     * @var string
     */
    protected $table = 'webauthn_credentials';

    /**
     * The user the credential belongs to.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sign_count' => 'integer',
            'transports' => 'array',
            'last_used_at' => 'datetime',
        ];
    }
}
