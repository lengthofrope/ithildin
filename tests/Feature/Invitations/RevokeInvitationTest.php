<?php

use App\Invitations\Invitations;
use App\Models\Invitation;
use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MembershipAction;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * An open invitation to the realm, created by a global admin, with its creation event removed so only revoke events remain.
 */
function openInvitation(Realm $realm): Invitation
{
    app(Invitations::class)->create(User::factory()->globalAdmin()->create(), $realm, RealmRole::Contributor, 'Sam', null);
    MembershipEvent::query()->delete();

    return Invitation::sole();
}

it('lets a global admin revoke an invitation and logs it without a subject user', function () {
    $this->freezeSecond();
    $realm = Realm::factory()->create();
    $invitation = openInvitation($realm);
    $admin = User::factory()->globalAdmin()->create();

    app(Invitations::class)->revoke($admin, $invitation);

    $event = MembershipEvent::sole();
    expect($invitation->fresh()->revoked_at?->equalTo(now()))->toBeTrue()
        ->and($event->action)->toBe(MembershipAction::InvitationRevoked)
        ->and($event->realm_id)->toBe($realm->id)
        ->and($event->actor_id)->toBe($admin->id)
        ->and($event->subject_id)->toBeNull()
        ->and($event->invitation_id)->toBe($invitation->id)
        ->and($event->old_role)->toBeNull()
        ->and($event->new_role)->toBe(RealmRole::Contributor);
});
