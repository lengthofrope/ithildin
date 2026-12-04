<?php

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmResolver;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MemberAdministration;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A contributor whose default and active realm is Work and who is also in Home, removed from Work by its realm admin.
 *
 * @return array{User, Realm, Realm}
 */
function removedFromActiveDefaultRealm(): array
{
    $manager = app(MembershipManager::class);
    $work = Realm::factory()->create(['name' => 'Work']);
    $home = Realm::factory()->create(['name' => 'Home']);
    $member = User::factory()->create();
    $manager->add($member, $work, RealmRole::Contributor);
    $manager->add($member, $home, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($member, $work);
    $realmAdmin = User::factory()->create();
    $manager->add($realmAdmin, $work, RealmRole::RealmAdmin);

    app(MemberAdministration::class)->remove($realmAdmin, $member, $work);

    return [$member->refresh(), $work, $home];
}

it('answers 403 to a capture into the realm the member was removed from and creates no note', function () {
    [$member, $work] = removedFromActiveDefaultRealm();

    $this->actingAs($member)->postJson('/notes', ['text' => 'x', 'realm_id' => $work->id])->assertForbidden();

    expect(Note::where('realm_id', $work->id)->exists())->toBeFalse();
});

it('answers 403 to a switch to the realm the member was removed from', function () {
    [$member, $work] = removedFromActiveDefaultRealm();

    $this->actingAs($member)->from('/')->post('/realm', ['realm_id' => $work->id])->assertForbidden();
});

it('drops the realm from the switcher and falls back to the new default realm', function () {
    [$member, $work, $home] = removedFromActiveDefaultRealm();

    expect(app(ActiveRealmResolver::class)->resolve($member)?->is($home))->toBeTrue();
    $this->actingAs($member)->get('/')
        ->assertOk()
        ->assertSee('<option value="'.$home->id.'" selected>Home</option>', false)
        ->assertDontSeeText('Work');
});

it('captures into the new default realm after the removal', function () {
    [$member, $work, $home] = removedFromActiveDefaultRealm();

    $this->actingAs($member)->postJson('/notes', ['text' => 'After removal'])->assertCreated();

    expect(Note::sole()->realm_id)->toBe($home->id);
});
