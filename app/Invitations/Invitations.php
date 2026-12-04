<?php

namespace App\Invitations;

use App\Models\Invitation;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipAction;
use App\Realms\MembershipLog;
use App\Realms\RealmAccess;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Single-use invitations to a realm with a role: only the realm's admins and global admins issue them, and only the token's hash is stored.
 */
class Invitations
{
    private const int TOKEN_LENGTH = 40;

    private const int VALID_DAYS = 7;

    /**
     * @param RealmAccess $access the rule for who may manage the members of a realm
     * @param MembershipLog $log the single writer of membership events
     */
    public function __construct(
        private readonly RealmAccess $access,
        private readonly MembershipLog $log,
    ) {
    }

    /**
     * Invite a person to the realm with a role, log it, and return the plain token; it is not stored and cannot be shown again.
     *
     * @throws AuthorizationException when the actor may not manage the members of the realm
     */
    public function create(User $actor, Realm $realm, RealmRole $role, string $name, ?string $relation): string
    {
        if (! $this->access->mayManageMembers($actor, $realm)) {
            throw new AuthorizationException('You may not invite people to this realm.');
        }

        $token = Str::random(self::TOKEN_LENGTH);

        DB::transaction(function () use ($actor, $realm, $role, $name, $relation, $token): void {
            $invitation = Invitation::create([
                'realm_id' => $realm->id,
                'role' => $role,
                'name' => $name,
                'relation' => $relation,
                'inviter_id' => $actor->id,
                'token_hash' => $this->hash($token),
                'expires_at' => now()->addDays(self::VALID_DAYS),
            ]);

            $this->log->record($realm, $actor, MembershipAction::Invited, null, null, $role, $invitation);
        });

        return $token;
    }

    /**
     * Revoke an open invitation so its link no longer works, and log it; an invitation that is already accepted or revoked stays as it is.
     *
     * @throws AuthorizationException when the actor may not manage the members of the invitation's realm
     */
    public function revoke(User $actor, Invitation $invitation): void
    {
        $realm = $invitation->realm;

        if (! $this->access->mayManageMembers($actor, $realm)) {
            throw new AuthorizationException('You may not revoke invitations to this realm.');
        }

        DB::transaction(function () use ($actor, $invitation, $realm): void {
            $invitation = Invitation::query()->lockForUpdate()->findOrFail($invitation->id);

            if ($invitation->accepted_at !== null || $invitation->revoked_at !== null) {
                return;
            }

            $invitation->update(['revoked_at' => now()]);

            $this->log->record(
                $realm,
                $actor,
                MembershipAction::InvitationRevoked,
                $invitation->subject,
                null,
                $invitation->role,
                $invitation,
            );
        });
    }

    /**
     * The SHA-256 hash under which a token is stored.
     */
    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
