<?php

use App\Models\Invitation;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\RealmRole;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Store an invitation with the given overrides on top of a complete set of attributes.
 *
 * @param  array<string, mixed>  $overrides
 */
function storeInvitation(array $overrides = []): Invitation
{
    return Invitation::create(array_merge([
        'realm_id' => Realm::factory()->create()->id,
        'role' => RealmRole::Contributor,
        'name' => 'Sam',
        'relation' => 'brother',
        'subject_id' => null,
        'inviter_id' => User::factory()->create()->id,
        'token_hash' => hash('sha256', 'plain-token'),
        'expires_at' => now()->addDays(7),
    ], $overrides))->fresh();
}

it('stores an invitation with its realm, role, people, token hash and times', function () {
    $realm = Realm::factory()->create();
    $inviter = User::factory()->create();
    $subject = User::factory()->create();
    $accepter = User::factory()->create();

    $invitation = storeInvitation([
        'realm_id' => $realm->id,
        'role' => RealmRole::RealmAdmin,
        'subject_id' => $subject->id,
        'inviter_id' => $inviter->id,
        'accepted_at' => now(),
        'accepted_by_id' => $accepter->id,
        'revoked_at' => now(),
    ]);

    expect($invitation->role)->toBe(RealmRole::RealmAdmin)
        ->and($invitation->name)->toBe('Sam')
        ->and($invitation->relation)->toBe('brother')
        ->and($invitation->token_hash)->toBe(hash('sha256', 'plain-token'))
        ->and($invitation->expires_at)->toBeInstanceOf(DateTimeInterface::class)
        ->and($invitation->accepted_at)->toBeInstanceOf(DateTimeInterface::class)
        ->and($invitation->revoked_at)->toBeInstanceOf(DateTimeInterface::class)
        ->and($invitation->realm->is($realm))->toBeTrue()
        ->and($invitation->inviter->is($inviter))->toBeTrue()
        ->and($invitation->subject->is($subject))->toBeTrue()
        ->and($invitation->acceptedBy->is($accepter))->toBeTrue();
});

it('stores an open invitation without relation, subject user or acceptance', function () {
    $invitation = storeInvitation(['relation' => null]);

    expect($invitation->relation)->toBeNull()
        ->and($invitation->subject)->toBeNull()
        ->and($invitation->accepted_at)->toBeNull()
        ->and($invitation->revoked_at)->toBeNull()
        ->and($invitation->acceptedBy)->toBeNull();
});

it('never serialises the token hash', function () {
    expect(storeInvitation()->toArray())->not->toHaveKey('token_hash');
});

it('refuses two invitations with the same token hash', function () {
    storeInvitation();

    storeInvitation();
})->throws(QueryException::class);

it('keeps the invitation when its inviter or accepting user is deleted', function () {
    $inviter = User::factory()->create();
    $accepter = User::factory()->create();
    $invitation = storeInvitation(['inviter_id' => $inviter->id, 'accepted_by_id' => $accepter->id, 'accepted_at' => now()]);

    $inviter->delete();
    $accepter->delete();

    expect($invitation->fresh())->not->toBeNull()
        ->and($invitation->fresh()->inviter_id)->toBeNull()
        ->and($invitation->fresh()->accepted_by_id)->toBeNull();
});

it('drops the invitations of a deleted realm or subject user', function () {
    $realm = Realm::factory()->create();
    $subject = User::factory()->create();
    $ofRealm = storeInvitation(['realm_id' => $realm->id]);
    $ofSubject = storeInvitation(['subject_id' => $subject->id, 'token_hash' => hash('sha256', 'other-token')]);

    $realm->delete();
    $subject->delete();

    expect($ofRealm->fresh())->toBeNull()
        ->and($ofSubject->fresh())->toBeNull();
});

/**
 * Store a pending invitation for a subject-only member of a realm, optionally with the membership left out.
 *
 * @return array{0: Invitation, 1: User, 2: Realm}
 */
function subjectInvitation(bool $withMembership = true): array
{
    $realm = Realm::factory()->create();
    $subject = User::factory()->create(['username' => null, 'password' => null]);

    if ($withMembership) {
        RealmMembership::factory()->create(['user_id' => $subject->id, 'realm_id' => $realm->id]);
    }

    $invitation = storeInvitation(['realm_id' => $realm->id, 'subject_id' => $subject->id]);

    return [$invitation, $subject, $realm];
}

it('lists a subject invitation as pending while the subject is a subject-only member of the realm', function () {
    [$invitation] = subjectInvitation();

    expect(Invitation::pending()->pluck('id')->all())->toBe([$invitation->id]);
});

it('drops a subject invitation from pending once the subject is removed from the realm', function () {
    [$invitation, $subject, $realm] = subjectInvitation();

    RealmMembership::where('user_id', $subject->id)->where('realm_id', $realm->id)->delete();

    expect(Invitation::pending()->pluck('id')->all())->toBe([]);
});

it('drops a subject invitation from pending once the subject has a username or a password', function (array $credentials) {
    [$invitation, $subject] = subjectInvitation();

    $subject->forceFill($credentials)->save();

    expect(Invitation::pending()->pluck('id')->all())->toBe([]);
})->with([
    'username' => [['username' => 'grandma']],
    'password' => [['password' => 'a-long-password-1']],
]);

it('keeps a plain invitation pending whatever memberships exist', function () {
    $invitation = storeInvitation();

    expect(Invitation::pending()->pluck('id')->all())->toBe([$invitation->id]);
});

it('still excludes accepted, revoked and expired subject invitations', function () {
    [$invitation] = subjectInvitation();

    $invitation->update(['revoked_at' => now()]);

    expect(Invitation::pending()->count())->toBe(0);
});
