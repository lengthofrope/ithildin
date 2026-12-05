<?php

namespace App\Security;

use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\RealmRole;
use App\Models\WebAuthnCredential;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Knows which second factors a user has confirmed; the one place that decides whether
 * the password step must be followed by a second step, and that a user who must have one keeps it.
 */
class SecondFactors
{
    /**
     * Tell whether the user has at least one confirmed second factor: confirmed TOTP or a registered
     * security key.
     */
    public function hasConfirmed(User $user): bool
    {
        return $user->totp_confirmed_at !== null
            || WebAuthnCredential::query()->where('user_id', $user->getKey())->exists();
    }

    /**
     * Tell whether the user must have a confirmed second factor: a global admin, or a user who is
     * realm admin in at least one realm.
     */
    public function isRequired(User $user): bool
    {
        return $user->is_global_admin
            || RealmMembership::query()
                ->where('user_id', $user->getKey())
                ->where('role', RealmRole::RealmAdmin)
                ->exists();
    }

    /**
     * Run a change that may take away one of the user's confirmed factors, and undo it when it would leave
     * a user who must have a second factor and had a confirmed one without one. The user's row stays locked meanwhile, so two
     * concurrent removals cannot each leave the other's factor as the last one and then both succeed. After a
     * refusal the user model is reloaded, so it shows the stored factors rather than the undone change.
     *
     * @template TResult
     *
     * @param Closure(): TResult $change the removal or reset to run
     * @param string $field the input field the refusal is reported on
     *
     * @return TResult what the change returned
     *
     * @throws ValidationException when the change would leave a user who must have a factor without a confirmed one
     */
    public function keepingOneWhenRequired(User $user, string $field, Closure $change): mixed
    {
        try {
            return DB::transaction(function () use ($user, $field, $change) {
                User::query()->whereKey($user->getKey())->lockForUpdate()->first();
                $user->refresh();
                $hadConfirmed = $this->hasConfirmed($user);

                $result = $change();

                if ($hadConfirmed && $this->isRequired($user) && ! $this->hasConfirmed($user->refresh())) {
                    throw ValidationException::withMessages([
                        $field => __('Global admins and realm admins must keep at least one second factor.'),
                    ]);
                }

                return $result;
            });
        } catch (ValidationException $refusal) {
            $user->refresh();

            throw $refusal;
        }
    }
}
