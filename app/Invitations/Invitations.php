<?php

namespace App\Invitations;

use App\Models\Invitation;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MembershipAction;
use App\Realms\MembershipLog;
use App\Realms\MembershipManager;
use App\Realms\RealmAccess;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Single-use invitations to a realm with a role: only the realm's admins and global admins issue them, and only the token's hash is stored.
 */
class Invitations
{
    private const int TOKEN_LENGTH = 40;

    private const int VALID_DAYS = 7;

    private const int MIN_PASSWORD_LENGTH = 12;

    /**
     * @param RealmAccess $access the rule for who may manage the members of a realm
     * @param MembershipLog $log the single writer of membership events
     * @param MembershipManager $memberships the single writer of memberships
     */
    public function __construct(
        private readonly RealmAccess $access,
        private readonly MembershipLog $log,
        private readonly MembershipManager $memberships,
    ) {
    }

    /**
     * Invite a person to the realm with a role, log it, and return the plain token; it is not stored and cannot be shown again.
     *
     * @throws AuthorizationException when the actor may not manage the members of the realm
     */
    public function create(User $actor, Realm $realm, RealmRole $role, string $name, ?string $relation): string
    {
        $this->authoriseInviting($actor, $realm);

        return $this->issue($actor, $realm, $role, $name, $relation, null);
    }

    /**
     * Invite a subject-only member of the realm to sign in with the role their membership has now, named and related as it says, log it,
     * and return the plain token; accepting gives that same user credentials and leaves the role as it is.
     *
     * @throws AuthorizationException when the actor may not manage the members of the realm, or the user already has credentials
     *     or is not a member of the realm
     */
    public function createForSubject(User $actor, User $subject, Realm $realm): string
    {
        $this->authoriseInviting($actor, $realm);

        $membership = $this->subjectMembership($subject, $realm);

        if ($membership === null) {
            throw new AuthorizationException('Only a member without a login can be invited to sign in.');
        }

        return $this->issue($actor, $realm, $membership->role, $subject->name, $membership->relation, $subject);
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
     * Accept an invitation with the chosen username and password: a new person gets a user named after the invitation and a membership
     * with the invited role and relation; a subject-only member gets the credentials on their own user and the invited role on their membership.
     * The invitation is marked accepted and the change logged, all with the invitation row locked.
     *
     * @throws InvitationUnavailable when the token is unknown, expired, revoked or already accepted, or its subject has credentials by now
     *     or is no longer a member of the realm
     * @throws ValidationException when the username is blank or taken or the password is shorter than 12 characters; the invitation stays usable
     */
    public function accept(string $token, string $username, string $password): User
    {
        return DB::transaction(function () use ($token, $username, $password): User {
            $invitation = $this->lockedUsableInvitation($token);

            $subject = $this->lockedSubject($invitation);

            $this->validateCredentials($username, $password);

            $credentials = ['username' => $username, 'password' => $password];

            if ($subject === null) {
                $user = $this->withUniqueUsername(fn (): User => User::create(['name' => $invitation->name, ...$credentials]));
                $this->memberships->add($user, $invitation->realm, $invitation->role, $invitation->relation);
                $oldRole = null;
            } else {
                $user = $subject;
                $this->withUniqueUsername(fn (): bool => $user->update($credentials));
                $oldRole = $this->memberships->changeRole($user, $invitation->realm, $invitation->role);
            }

            $invitation->update(['accepted_at' => now(), 'accepted_by_id' => $user->id]);

            $this->log->record(
                $invitation->realm,
                $user,
                MembershipAction::Joined,
                $user,
                $oldRole,
                $invitation->role,
                $invitation,
            );

            return $user;
        });
    }

    /**
     * Accept an invitation for the signed-in user's existing account: they get a membership with the invited role and relation,
     * the invitation is marked accepted by them and the change logged, all with the invitation and user rows locked.
     *
     * @throws InvitationUnavailable when the token is unknown, expired, revoked or already accepted
     * @throws InvitationRefused when the user is already a member of the realm, or the invitation gives a subject-only member credentials;
     *     nothing changes and the invitation stays usable
     */
    public function acceptForAccount(string $token, User $user): RealmMembership
    {
        return DB::transaction(function () use ($token, $user): RealmMembership {
            $invitation = $this->lockedUsableInvitation($token);

            if ($invitation->subject_id !== null) {
                throw InvitationRefused::forSubject();
            }

            User::query()->lockForUpdate()->findOrFail($user->id);

            if (RealmMembership::where('user_id', $user->id)->where('realm_id', $invitation->realm_id)->exists()) {
                throw InvitationRefused::alreadyMember();
            }

            $membership = $this->memberships->add($user, $invitation->realm, $invitation->role, $invitation->relation);

            $invitation->update(['accepted_at' => now(), 'accepted_by_id' => $user->id]);

            $this->log->record(
                $invitation->realm,
                $user,
                MembershipAction::Joined,
                $user,
                null,
                $invitation->role,
                $invitation,
            );

            return $membership;
        });
    }

    /**
     * The invitation stored under the token's hash, to show before it is accepted; nothing is locked or changed.
     *
     * @throws InvitationUnavailable when the token is unknown, expired, revoked or already accepted
     */
    public function findUsable(string $token): Invitation
    {
        return $this->usable(Invitation::query()->where('token_hash', $this->hash($token))->first());
    }

    /**
     * The invitation stored under the token's hash, with its row locked for the rest of the transaction.
     *
     * @throws InvitationUnavailable when the token is unknown, expired, revoked or already accepted
     */
    private function lockedUsableInvitation(string $token): Invitation
    {
        return $this->usable(Invitation::query()->where('token_hash', $this->hash($token))->lockForUpdate()->first());
    }

    /**
     * The invitation when it can still be accepted.
     *
     * @throws InvitationUnavailable when there is no invitation, or it is expired, revoked or already accepted
     */
    private function usable(?Invitation $invitation): Invitation
    {
        if ($invitation === null || ! $invitation->isUsable()) {
            throw new InvitationUnavailable();
        }

        return $invitation;
    }

    /**
     * Allow only the realm's admins and global admins to invite people to it.
     *
     * @throws AuthorizationException when the actor may not manage the members of the realm
     */
    private function authoriseInviting(User $actor, Realm $realm): void
    {
        if (! $this->access->mayManageMembers($actor, $realm)) {
            throw new AuthorizationException('You may not invite people to this realm.');
        }
    }

    /**
     * The invitation's subject with their row locked, or null for an invitation to a new person.
     *
     * @throws InvitationUnavailable when the subject has credentials by now or is no longer a member of the realm
     */
    private function lockedSubject(Invitation $invitation): ?User
    {
        if ($invitation->subject_id === null) {
            return null;
        }

        $subject = User::query()->lockForUpdate()->findOrFail($invitation->subject_id);

        if ($this->subjectMembership($subject, $invitation->realm) === null) {
            throw new InvitationUnavailable();
        }

        return $subject;
    }

    /**
     * The subject's membership of the realm while they are a subject-only member: no username and no password; null otherwise.
     */
    private function subjectMembership(User $subject, Realm $realm): ?RealmMembership
    {
        if ($subject->username !== null || $subject->password !== null) {
            return null;
        }

        return RealmMembership::where('user_id', $subject->id)->where('realm_id', $realm->id)->first();
    }

    /**
     * Store an invitation under the hash of a new token, log it, and return the plain token.
     */
    private function issue(User $actor, Realm $realm, RealmRole $role, string $name, ?string $relation, ?User $subject): string
    {
        $token = Str::random(self::TOKEN_LENGTH);

        DB::transaction(function () use ($actor, $realm, $role, $name, $relation, $subject, $token): void {
            $invitation = Invitation::create([
                'realm_id' => $realm->id,
                'role' => $role,
                'name' => $name,
                'relation' => $relation,
                'subject_id' => $subject?->id,
                'inviter_id' => $actor->id,
                'token_hash' => $this->hash($token),
                'expires_at' => now()->addDays(self::VALID_DAYS),
            ]);

            $this->log->record($realm, $actor, MembershipAction::Invited, $subject, null, $role, $invitation);
        });

        return $token;
    }

    /**
     * Check the chosen credentials against the account rules: a unique username and a password of at least 12 characters.
     *
     * @throws ValidationException
     */
    private function validateCredentials(string $username, string $password): void
    {
        Validator::make(
            ['username' => $username, 'password' => $password],
            [
                'username' => ['required', 'string', 'max:255', 'unique:users,username'],
                'password' => ['required', 'string', 'min:'.self::MIN_PASSWORD_LENGTH],
            ],
        )->validate();
    }

    /**
     * Run a write that stores the chosen username, turning a username another account took after the uniqueness check into a validation error.
     *
     * @template TResult
     *
     * @param \Closure(): TResult $write
     * @return TResult
     *
     * @throws ValidationException
     */
    private function withUniqueUsername(\Closure $write): mixed
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['username' => __('validation.unique', ['attribute' => 'username'])]);
        }
    }

    /**
     * The SHA-256 hash under which a token is stored.
     */
    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
