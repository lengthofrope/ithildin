<?php

use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\RealmRole;
use App\Security\PendingSecondStep;
use App\Security\SecondFactors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/**
 * Create a global admin without any confirmed second factor and pass the password step for them.
 */
function adminPastPasswordStepWithoutFactor(): User
{
    $admin = User::factory()->globalAdmin()->create(['username' => 'gandalf']);

    test()->post('/login', ['username' => 'gandalf', 'password' => 'password']);

    return $admin;
}

it('leaves a global admin without a confirmed factor signed out and sends them to factor setup', function () {
    $admin = User::factory()->globalAdmin()->create(['username' => 'gandalf']);

    $this->post('/login', ['username' => 'gandalf', 'password' => 'password'])
        ->assertRedirect('/login/setup')
        ->assertSessionHas(PendingSecondStep::SESSION_KEY.'.user_id', $admin->id);

    $this->assertGuest();
});

it('shows factor setup to a global admin who passed the password step without a factor', function () {
    adminPastPasswordStepWithoutFactor();

    $this->get('/login/setup')->assertOk();
    $this->assertGuest();
});

it('sends a visitor without a pending password step from factor setup back to sign-in', function () {
    $this->get('/login/setup')->assertRedirect('/login');
});

it('sends a global admin pending factor setup from every other route back to setup', function (string $method, string $uri) {
    adminPastPasswordStepWithoutFactor();

    $this->call($method, $uri)->assertRedirect('/login/setup');
    $this->assertGuest();
})->with([
    'home' => ['GET', '/'],
    'sign-in form' => ['GET', '/login'],
    'second step' => ['GET', '/login/verify'],
    'password step' => ['POST', '/login'],
]);

it('keeps the health check reachable while factor setup is pending', function () {
    adminPastPasswordStepWithoutFactor();

    $this->get('/up')->assertOk();
});

it('ends the forced factor setup once the global admin has a confirmed factor', function () {
    $admin = adminPastPasswordStepWithoutFactor();

    $admin->forceFill(['totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_confirmed_at' => now()])->save();

    $this->get('/login/setup')->assertRedirect('/login/verify');
    $this->get('/login/verify')->assertOk();
    $this->assertGuest();
});

it('sends a global admin pending factor setup from any route in the web group back to setup', function () {
    Route::middleware('web')->get('/gate-probe', fn () => 'reached');

    adminPastPasswordStepWithoutFactor();

    $this->get('/gate-probe')->assertRedirect('/login/setup');
});

it('requires a second factor of global admins and realm admins only', function (string $case, bool $expected) {
    $user = User::factory()->create(['is_global_admin' => $case === 'global admin']);

    match ($case) {
        'realm admin' => RealmMembership::factory()->create(['user_id' => $user->id, 'role' => RealmRole::RealmAdmin]),
        'realm admin among other roles' => collect([RealmRole::Contributor, RealmRole::RealmAdmin, RealmRole::ReaderAll])
            ->each(fn (RealmRole $role) => RealmMembership::factory()->create(['user_id' => $user->id, 'role' => $role])),
        'contributor' => RealmMembership::factory()->create(['user_id' => $user->id, 'role' => RealmRole::Contributor]),
        'reader' => RealmMembership::factory()->create(['user_id' => $user->id, 'role' => RealmRole::ReaderAll]),
        default => null,
    };

    expect(app(SecondFactors::class)->isRequired($user))->toBe($expected);
})->with([
    'global admin' => ['global admin', true],
    'realm admin' => ['realm admin', true],
    'realm admin among other roles' => ['realm admin among other roles', true],
    'contributor' => ['contributor', false],
    'reader' => ['reader', false],
    'member without memberships' => ['none', false],
]);

it('sends a realm admin without a confirmed factor to forced setup and gates every other route', function () {
    $admin = User::factory()->create(['username' => 'galadriel']);
    RealmMembership::factory()->create(['user_id' => $admin->id, 'role' => RealmRole::RealmAdmin]);

    $this->post('/login', ['username' => 'galadriel', 'password' => 'password'])
        ->assertRedirect('/login/setup')
        ->assertSessionHas(PendingSecondStep::SESSION_KEY.'.user_id', $admin->id);
    $this->assertGuest();

    $this->get('/')->assertRedirect('/login/setup');
    $this->get('/login/setup')->assertOk();
});

it('signs a contributor without a factor straight in', function () {
    $user = User::factory()->create(['username' => 'samwise']);
    RealmMembership::factory()->create(['user_id' => $user->id, 'role' => RealmRole::Contributor]);

    $this->post('/login', ['username' => 'samwise', 'password' => 'password']);

    $this->assertAuthenticatedAs($user);
});
