<?php

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Realms\MemberDirectory;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @return array{0: Realm, 1: User}
 */
function directoryScene(): array
{
    $realm = Realm::factory()->create();
    $admin = User::factory()->create();
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);

    return [$realm, $admin];
}

it('lists every member of the realm with name, relation and role, and nobody from another realm', function () {
    [$realm, $admin] = directoryScene();
    $sam = User::factory()->create(['name' => 'Sam']);
    app(MembershipManager::class)->add($sam, $realm, RealmRole::Contributor, 'friend');
    $stranger = User::factory()->create(['name' => 'Stranger']);
    app(MembershipManager::class)->add($stranger, Realm::factory()->create(), RealmRole::Contributor);

    $rows = app(MemberDirectory::class)->members($admin, $realm);

    expect($rows->pluck('name')->all())->toEqualCanonicalizing([$admin->name, 'Sam'])
        ->and($rows->firstWhere('name', 'Sam')->relation)->toBe('friend')
        ->and($rows->firstWhere('name', 'Sam')->role)->toBe(RealmRole::Contributor);
});

it('names the sign-in method of each member', function () {
    [$realm, $admin] = directoryScene();
    $memberships = app(MembershipManager::class);
    $subject = User::create(['name' => 'Grandma']);
    $memberships->add($subject, $realm, RealmRole::ReaderOwn, 'grandmother');
    $totp = User::factory()->create(['name' => 'Totp', 'totp_confirmed_at' => now()]);
    $memberships->add($totp, $realm, RealmRole::Contributor);
    $key = User::factory()->create(['name' => 'Key']);
    WebAuthnCredential::query()->create([
        'user_id' => $key->id, 'name' => 'Key', 'credential_id' => 'cred-1', 'credential_source' => 'src', 'transports' => [],
    ]);
    $memberships->add($key, $realm, RealmRole::Contributor);
    $plain = User::factory()->create(['name' => 'Plain']);
    $memberships->add($plain, $realm, RealmRole::Contributor);

    $methods = app(MemberDirectory::class)->members($admin, $realm)->pluck('signIn', 'name');

    expect($methods['Grandma'])->toBe('No login')
        ->and($methods['Totp'])->toBe('Password and authenticator app')
        ->and($methods['Key'])->toBe('Security key')
        ->and($methods['Plain'])->toBe('Password');
});

it('marks only members without credentials as able to be invited to sign in', function () {
    [$realm, $admin] = directoryScene();
    $subject = User::create(['name' => 'Grandma']);
    app(MembershipManager::class)->add($subject, $realm, RealmRole::ReaderOwn);

    $rows = app(MemberDirectory::class)->members($admin, $realm);

    expect($rows->firstWhere('name', 'Grandma')->canBeInvited)->toBeTrue()
        ->and($rows->firstWhere('name', $admin->name)->canBeInvited)->toBeFalse();
});

it('counts shared and private notes authored in this realm only', function () {
    [$realm, $admin] = directoryScene();
    $sam = User::factory()->create(['name' => 'Sam']);
    app(MembershipManager::class)->add($sam, $realm, RealmRole::Contributor);
    Note::factory()->count(2)->create(['realm_id' => $realm->id, 'author_id' => $sam->id]);
    Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $sam->id]);
    Note::factory()->create(['realm_id' => Realm::factory()->create()->id, 'author_id' => $sam->id]);
    Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $admin->id]);

    $row = app(MemberDirectory::class)->members($admin, $realm)->firstWhere('name', 'Sam');

    expect($row->sharedNotes)->toBe(2)->and($row->privateNotes)->toBe(1);
});

it('shows the last activity or null', function () {
    [$realm, $admin] = directoryScene();
    $active = User::factory()->create(['name' => 'Active', 'last_active_at' => now()->subHour()]);
    app(MembershipManager::class)->add($active, $realm, RealmRole::Contributor);

    $rows = app(MemberDirectory::class)->members($admin, $realm);

    expect($rows->firstWhere('name', 'Active')->lastActiveAt->isSameAs('Y-m-d H', now()->subHour()))->toBeTrue()
        ->and($rows->firstWhere('name', $admin->name)->lastActiveAt)->toBeNull();
});

it('marks a member changeable only when the viewer may change them', function () {
    [$realm, $admin] = directoryScene();
    $sam = User::factory()->create(['name' => 'Sam']);
    app(MembershipManager::class)->add($sam, $realm, RealmRole::Contributor);
    $global = User::factory()->create(['name' => 'Gina', 'is_global_admin' => true]);
    app(MembershipManager::class)->add($global, $realm, RealmRole::Contributor);

    $rows = app(MemberDirectory::class)->members($admin, $realm);

    expect($rows->firstWhere('name', 'Sam')->changeable)->toBeTrue()
        ->and($rows->firstWhere('name', 'Gina')->changeable)->toBeFalse()
        ->and($rows->firstWhere('name', $admin->name)->changeable)->toBeFalse();
});

it('labels a member with a username but no password as having a login in progress, not "No login"', function () {
    [$realm, $admin] = directoryScene();
    $half = User::factory()->create(['name' => 'Half', 'username' => 'half', 'password' => null]);
    app(MembershipManager::class)->add($half, $realm, RealmRole::Contributor);

    $row = app(MemberDirectory::class)->members($admin, $realm)->firstWhere('name', 'Half');

    expect($row->signIn)->not->toBe('No login')
        ->and($row->canBeInvited)->toBeFalse();
});
