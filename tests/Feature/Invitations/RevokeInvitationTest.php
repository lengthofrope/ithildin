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

it('lets a realm admin revoke an invitation to their own realm', function () {
    $realm = Realm::factory()->create();
    $invitation = openInvitation($realm);
    $realmAdmin = User::factory()->create();
    RealmMembership::factory()->for($realmAdmin)->for($realm)->create(['role' => RealmRole::RealmAdmin]);

    app(Invitations::class)->revoke($realmAdmin, $invitation);

    expect($invitation->fresh()->revoked_at)->not->toBeNull()
        ->and(MembershipEvent::sole()->actor_id)->toBe($realmAdmin->id);
});

it('refuses any other actor and changes nothing', function (?RealmRole $role) {
    $realm = Realm::factory()->create();
    $invitation = openInvitation($realm);
    $actor = User::factory()->create();
    RealmMembership::factory()->for($actor)->for(Realm::factory())->create(['role' => RealmRole::RealmAdmin]);
    if ($role !== null) {
        RealmMembership::factory()->for($actor)->for($realm)->create(['role' => $role]);
    }

    expect(fn () => app(Invitations::class)->revoke($actor, $invitation))
        ->toThrow(AuthorizationException::class);
    expect($invitation->fresh()->revoked_at)->toBeNull()
        ->and(MembershipEvent::count())->toBe(0);
})->with([
    'contributor' => [RealmRole::Contributor],
    'reader_all' => [RealmRole::ReaderAll],
    'reader_own' => [RealmRole::ReaderOwn],
    'realm admin of another realm only' => [null],
]);

it('leaves an invitation that is already revoked or accepted unchanged and logs nothing', function (string $column) {
    $realm = Realm::factory()->create();
    $invitation = openInvitation($realm);
    $usedAt = now()->subDay()->startOfSecond();
    $invitation->update([$column => $usedAt]);

    app(Invitations::class)->revoke(User::factory()->globalAdmin()->create(), $invitation);

    $fresh = $invitation->fresh();
    expect($fresh->{$column}->equalTo($usedAt))->toBeTrue()
        ->and($column === 'accepted_at' ? $fresh->revoked_at : null)->toBeNull()
        ->and(MembershipEvent::count())->toBe(0);
})->with(['revoked' => ['revoked_at'], 'accepted' => ['accepted_at']]);

it('does not revoke the invitation when its event cannot be written', function () {
    $realm = Realm::factory()->create();
    $invitation = openInvitation($realm);
    MembershipEvent::creating(fn () => throw new RuntimeException('log unavailable'));

    expect(fn () => app(Invitations::class)->revoke(User::factory()->globalAdmin()->create(), $invitation))
        ->toThrow(RuntimeException::class, 'log unavailable');
    expect($invitation->fresh()->revoked_at)->toBeNull();
});
