<?php

use App\Invitations\Invitations;
use App\Models\Invitation;
use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MembershipAction;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

/**
 * Invite Sam to the realm as contributor through a global admin, remove the creation event so only accept events remain, and return the plain token.
 */
function invitationToken(Realm $realm): string
{
    $token = app(Invitations::class)->create(
        User::factory()->globalAdmin()->create(),
        $realm,
        RealmRole::Contributor,
        'Sam Jansen',
        'brother',
    );
    MembershipEvent::query()->delete();

    return $token;
}

it('creates the user named after the invitation with the chosen username and password', function () {
    $token = invitationToken(Realm::factory()->create());

    $user = app(Invitations::class)->accept($token, 'sam', 'correct horse battery');

    $stored = User::where('username', 'sam')->sole();
    expect($stored->id)->toBe($user->id)
        ->and($stored->name)->toBe('Sam Jansen')
        ->and(Hash::check('correct horse battery', $stored->password))->toBeTrue()
        ->and($stored->is_global_admin)->toBeFalse();
});

it('adds the user to the realm with the invited role and relation', function () {
    $realm = Realm::factory()->create();
    $token = invitationToken($realm);

    $user = app(Invitations::class)->accept($token, 'sam', 'correct horse battery');

    $membership = RealmMembership::where('user_id', $user->id)->sole();
    expect($membership->realm_id)->toBe($realm->id)
        ->and($membership->role)->toBe(RealmRole::Contributor)
        ->and($membership->relation)->toBe('brother')
        ->and($membership->is_default)->toBeTrue();
});

it('marks the invitation accepted by the new user and logs joined', function () {
    $this->freezeSecond();
    $realm = Realm::factory()->create();
    $token = invitationToken($realm);

    $user = app(Invitations::class)->accept($token, 'sam', 'correct horse battery');

    $invitation = Invitation::sole();
    $event = MembershipEvent::sole();
    expect($invitation->accepted_at?->equalTo(now()))->toBeTrue()
        ->and($invitation->accepted_by_id)->toBe($user->id)
        ->and($invitation->revoked_at)->toBeNull()
        ->and($event->action)->toBe(MembershipAction::Joined)
        ->and($event->realm_id)->toBe($realm->id)
        ->and($event->actor_id)->toBe($user->id)
        ->and($event->subject_id)->toBe($user->id)
        ->and($event->invitation_id)->toBe($invitation->id)
        ->and($event->old_role)->toBeNull()
        ->and($event->new_role)->toBe(RealmRole::Contributor);
});

it('creates nothing and leaves the invitation open when the joined event cannot be written', function () {
    $token = invitationToken(Realm::factory()->create());
    $usersBefore = User::count();
    MembershipEvent::creating(fn () => throw new RuntimeException('log unavailable'));

    expect(fn () => app(Invitations::class)->accept($token, 'sam', 'correct horse battery'))
        ->toThrow(RuntimeException::class, 'log unavailable');
    expect(User::count())->toBe($usersBefore)
        ->and(User::where('username', 'sam')->exists())->toBeFalse()
        ->and(Invitation::sole()->accepted_at)->toBeNull();
});
