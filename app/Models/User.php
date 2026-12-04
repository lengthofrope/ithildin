<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * A person known to the app: a member who signs in with a username and password, or a subject-only member with only a name.
 */
#[Fillable(['name', 'username', 'password'])]
#[Hidden(['password', 'remember_token', 'totp_secret'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Name a user without a name after their username, as the migration did for existing users.
     */
    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            $user->name ??= $user->username;
        });
    }

    /**
     * The security keys and passkeys the user registered, oldest first.
     *
     * @return HasMany<WebAuthnCredential, $this>
     */
    public function webAuthnCredentials(): HasMany
    {
        return $this->hasMany(WebAuthnCredential::class)->orderBy('id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_global_admin' => 'boolean',
            'last_active_at' => 'datetime',
            'totp_secret' => 'encrypted',
            'totp_confirmed_at' => 'datetime',
            'totp_last_used_step' => 'integer',
            'password' => 'hashed',
        ];
    }
}
