<?php

use App\Models\Invitation;
use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipAction;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function realmAdminFor(Realm $realm): User
{
    $admin = User::factory()->create(['name' => 'Ada Admin']);
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);

    return $admin;
}

function logEvent(Realm $realm, ?User $actor, ?User $subject, MembershipAction $action, ?string $at = null): MembershipEvent
{
    $event = MembershipEvent::create([
        'realm_id' => $realm->id, 'actor_id' => $actor?->id, 'subject_id' => $subject?->id,
        'action' => $action, 'new_role' => RealmRole::Contributor,
    ]);
    if ($at !== null) {
        $event->forceFill(['created_at' => $at])->save();
    }

    return $event;
}

it('shows the what each role allows panel with every role and the global admin', function () {
    $admin = realmAdminFor(Realm::factory()->create());

    $this->actingAs($admin)->get('/admin/users')->assertOk()
        ->assertSeeInOrder(['What each role allows', 'Reader (own data)', 'Reader (all shared)', 'Contributor', 'Realm admin', 'Admin (global)']);
});

it('lists membership events with actor, action, member and time', function () {
    $realm = Realm::factory()->create();
    $admin = realmAdminFor($realm);
    $member = User::factory()->create(['name' => 'Mia Member']);
    logEvent($realm, $admin, $member, MembershipAction::RoleChanged);

    $this->actingAs($admin)->get('/admin/users')->assertOk()
        ->assertSeeInOrder(['Recent membership events', 'Ada Admin', 'Role changed', 'Mia Member', 'ago']);
});

it('shows only the ten newest events of the active realm', function () {
    $realm = Realm::factory()->create();
    $admin = realmAdminFor($realm);
    $other = Realm::factory()->create();
    $oldest = User::factory()->create(['name' => 'Oldest Person']);
    $foreign = User::factory()->create(['name' => 'Foreign Person']);
    logEvent($realm, $admin, $oldest, MembershipAction::Joined, now()->subDays(5)->toDateTimeString());
    foreach (range(1, 10) as $i) {
        logEvent($realm, $admin, User::factory()->create(), MembershipAction::Removed, now()->subMinutes($i)->toDateTimeString());
    }
    logEvent($other, $admin, $foreign, MembershipAction::Joined);

    $this->actingAs($admin)->get('/admin/users')->assertOk()
        ->assertDontSee('Oldest Person')->assertDontSee('Foreign Person');
});

it('names the invitee of an invitation event that has no user yet', function () {
    $realm = Realm::factory()->create();
    $admin = realmAdminFor($realm);
    $invitation = Invitation::create([
        'realm_id' => $realm->id, 'role' => RealmRole::Contributor, 'name' => 'Newcomer Nina', 'inviter_id' => $admin->id,
        'revoked_at' => now(), 'token_hash' => bin2hex(random_bytes(32)), 'expires_at' => now()->addDay(),
    ]);
    MembershipEvent::create([
        'realm_id' => $realm->id, 'actor_id' => $admin->id, 'invitation_id' => $invitation->id,
        'action' => MembershipAction::Invited, 'new_role' => RealmRole::Contributor,
    ]);

    $this->actingAs($admin)->get('/admin/users')->assertOk()->assertSee('Newcomer Nina');
});
