<?php

use App\Models\Invitation;
use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipAction;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('stores a membership event with its action, roles, people and time', function () {
    $realm = Realm::factory()->create();
    $actor = User::factory()->create();
    $subject = User::factory()->create();

    $event = MembershipEvent::create([
        'realm_id' => $realm->id,
        'actor_id' => $actor->id,
        'subject_id' => $subject->id,
        'action' => MembershipAction::RoleChanged,
        'old_role' => RealmRole::ReaderAll,
        'new_role' => RealmRole::RealmAdmin,
    ])->fresh();

    expect($event->action)->toBe(MembershipAction::RoleChanged)
        ->and($event->old_role)->toBe(RealmRole::ReaderAll)
        ->and($event->new_role)->toBe(RealmRole::RealmAdmin)
        ->and($event->realm->is($realm))->toBeTrue()
        ->and($event->actor->is($actor))->toBeTrue()
        ->and($event->subject->is($subject))->toBeTrue()
        ->and($event->created_at)->not->toBeNull();
});

it('stores an event without roles', function () {
    $event = MembershipEvent::create([
        'realm_id' => Realm::factory()->create()->id,
        'actor_id' => null,
        'subject_id' => User::factory()->create()->id,
        'action' => MembershipAction::InvitationRevoked,
    ])->fresh();

    expect($event->old_role)->toBeNull()
        ->and($event->new_role)->toBeNull()
        ->and($event->actor)->toBeNull();
});

it('names the membership actions as the log stores them', function () {
    expect(array_map(fn (MembershipAction $action) => $action->value, MembershipAction::cases()))
        ->toBe(['subject_added', 'invited', 'invitation_revoked', 'joined', 'role_changed', 'removed', 'person_linked', 'person_unlinked']);
});

it('stores an invitation event without a subject user and links it to the invitation', function () {
    $realm = Realm::factory()->create();
    $actor = User::factory()->create();
    $invitation = Invitation::create([
        'realm_id' => $realm->id,
        'role' => RealmRole::Contributor,
        'name' => 'Sam',
        'inviter_id' => $actor->id,
        'token_hash' => hash('sha256', 'plain-token'),
        'expires_at' => now()->addDays(7),
    ]);

    $event = MembershipEvent::create([
        'realm_id' => $realm->id,
        'actor_id' => $actor->id,
        'subject_id' => null,
        'invitation_id' => $invitation->id,
        'action' => MembershipAction::Invited,
        'new_role' => RealmRole::Contributor,
    ])->fresh();

    expect($event->subject)->toBeNull()
        ->and($event->invitation->is($invitation))->toBeTrue();
});

it('keeps the event when its invitation is deleted', function () {
    $realm = Realm::factory()->create();
    $invitation = Invitation::create([
        'realm_id' => $realm->id,
        'role' => RealmRole::Contributor,
        'name' => 'Sam',
        'token_hash' => hash('sha256', 'plain-token'),
        'expires_at' => now()->addDays(7),
    ]);
    $event = MembershipEvent::create([
        'realm_id' => $realm->id,
        'invitation_id' => $invitation->id,
        'action' => MembershipAction::Invited,
        'new_role' => RealmRole::Contributor,
    ]);

    $invitation->delete();

    expect($event->fresh()->invitation_id)->toBeNull();
});
