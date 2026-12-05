<?php

use App\Invitations\InvitationUnavailable;
use App\Invitations\Invitations;
use App\Models\Invitation;
use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MembershipAction;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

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

it('refuses an unusable token with one error and creates nothing', function (Closure $makeUnusable) {
    $this->freezeSecond();
    $realm = Realm::factory()->create();
    $token = $makeUnusable(invitationToken($realm));
    $usersBefore = User::count();
    $membershipsBefore = RealmMembership::count();
    $eventsBefore = MembershipEvent::count();
    $invitationsBefore = Invitation::query()->get(['id', 'accepted_at', 'accepted_by_id', 'revoked_at'])->toArray();

    expect(fn () => app(Invitations::class)->accept($token, 'sam', 'correct horse battery'))
        ->toThrow(InvitationUnavailable::class, 'This invitation is no longer valid.');
    expect(User::count())->toBe($usersBefore)
        ->and(User::where('username', 'sam')->exists())->toBeFalse()
        ->and(RealmMembership::count())->toBe($membershipsBefore)
        ->and(MembershipEvent::count())->toBe($eventsBefore)
        ->and(Invitation::query()->get(['id', 'accepted_at', 'accepted_by_id', 'revoked_at'])->toArray())->toBe($invitationsBefore);
})->with([
    'expired at the moment it ends' => [function (string $token): string {
        test()->travel(7)->days();

        return $token;
    }],
    'revoked' => [function (string $token): string {
        app(Invitations::class)->revoke(User::factory()->globalAdmin()->create(), Invitation::sole());
        MembershipEvent::query()->delete();

        return $token;
    }],
    'already accepted' => [function (string $token): string {
        app(Invitations::class)->accept($token, 'first', 'correct horse battery');
        MembershipEvent::query()->delete();

        return $token;
    }],
    'unknown' => [fn (string $token): string => $token.'x'],
]);

/**
 * Snapshot the rows an accept may write, so a refused accept can be shown to have written nothing.
 *
 * @return array<string, mixed>
 */
function acceptSnapshot(): array
{
    return [
        'users' => User::query()->orderBy('id')->pluck('username')->all(),
        'memberships' => RealmMembership::count(),
        'events' => MembershipEvent::count(),
        'invitations' => Invitation::query()->get(['id', 'accepted_at', 'accepted_by_id', 'revoked_at'])->toArray(),
    ];
}

it('refuses invalid credentials as a validation error and leaves the invitation usable', function (Closure $arrange, string $username, string $password, string $field) {
    $realm = Realm::factory()->create();
    $token = invitationToken($realm);
    $arrange();
    $before = acceptSnapshot();

    try {
        app(Invitations::class)->accept($token, $username, $password);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe([$field]);
    }

    expect(acceptSnapshot())->toBe($before);
    $user = app(Invitations::class)->accept($token, 'sam-retry', '123456789012');
    expect(RealmMembership::where('user_id', $user->id)->sole()->realm_id)->toBe($realm->id);
})->with([
    'username taken by another account' => [fn () => User::factory()->create(['username' => 'sam']), 'sam', 'correct horse battery', 'username'],
    'blank username' => [fn () => null, '', 'correct horse battery', 'username'],
    'password one character short of twelve' => [fn () => null, 'sam', '12345678901', 'password'],
    'empty password' => [fn () => null, 'sam', '', 'password'],
]);

it('refuses a username taken between the check and the insert as a validation error and leaves the invitation usable', function () {
    $token = invitationToken(Realm::factory()->create());
    $before = acceptSnapshot();
    $raced = false;
    User::creating(function () use (&$raced): void {
        if (! $raced) {
            $raced = true;
            DB::table('users')->insert(['name' => 'Other Sam', 'username' => 'sam', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    try {
        app(Invitations::class)->accept($token, 'sam', 'correct horse battery');
        $this->fail('Expected a validation error.');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe(['username']);
    }

    expect(acceptSnapshot())->toBe($before)
        ->and(Invitation::sole()->isUsable())->toBeTrue();
});
