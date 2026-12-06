<?php

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A user who is a member of a realm with the given name.
 *
 * @param string[] $names
 */
function memberOfRealms(array $names): User
{
    $user = User::factory()->create();

    foreach ($names as $name) {
        app(MembershipManager::class)->add($user, Realm::factory()->create(['name' => $name]), RealmRole::Contributor);
    }

    return $user;
}

it('shows the active realm and the realms the user belongs to in the shell', function () {
    $user = memberOfRealms(['Music', 'Movies']);
    Realm::factory()->create(['name' => 'Strangers']);

    $this->actingAs($user)->get('/')
        ->assertOk()
        ->assertSee('<option value="'.Realm::firstWhere('name', 'Music')->id.'" selected>Music</option>', false)
        ->assertSeeText('Movies')
        ->assertDontSeeText('Strangers');
});

it('offers every realm to a global admin', function () {
    Realm::factory()->create(['name' => 'Music']);
    Realm::factory()->create(['name' => 'Movies']);

    $this->actingAs(User::factory()->globalAdmin()->create())->get('/')
        ->assertSeeText('Music')
        ->assertSeeText('Movies');
});

it('shows no switcher to a guest', function () {
    $this->get('/offline')->assertOk()->assertDontSee('data-realm-switch-form', false);
});

it('switches the active realm and returns to the page it came from', function () {
    $user = memberOfRealms(['Music', 'Movies']);
    $movies = Realm::firstWhere('name', 'Movies');

    $this->actingAs($user)->from('/account/security')
        ->post('/realm', ['realm_id' => $movies->id])
        ->assertRedirect('/account/security');

    expect($user->fresh()->active_realm_id)->toBe($movies->id);
    $this->actingAs($user->fresh())->get('/')
        ->assertSee('<option value="'.$movies->id.'" selected>Movies</option>', false);
});

it('answers 403 with an error screen and keeps the active realm when the user is no member', function () {
    $user = memberOfRealms(['Music']);
    $music = Realm::firstWhere('name', 'Music');
    $this->actingAs($user)->post('/realm', ['realm_id' => $music->id]);
    $foreign = Realm::factory()->create();

    $this->actingAs($user->fresh())->post('/realm', ['realm_id' => $foreign->id])
        ->assertForbidden()
        ->assertSeeText('You are not a member of this realm.');

    expect($user->fresh()->active_realm_id)->toBe($music->id);
});

it('rejects an unknown realm without changing the active realm', function () {
    $user = memberOfRealms(['Music']);

    $this->actingAs($user)->post('/realm', ['realm_id' => 999999])->assertSessionHasErrors('realm_id');

    expect($user->fresh()->active_realm_id)->toBeNull();
});

it('sends a guest to sign-in instead of switching', function () {
    $realm = Realm::factory()->create();

    $this->post('/realm', ['realm_id' => $realm->id])->assertRedirect('/login');
});

it('switches to the realm of a note and opens that note when the switch carries a note id', function () {
    $user = memberOfRealms(['Music', 'Movies']);
    $movies = Realm::firstWhere('name', 'Movies');
    $note = Note::factory()->create(['realm_id' => $movies->id, 'author_id' => $user->id]);

    $this->actingAs($user)->from('/account/data')
        ->post('/realm', ['realm_id' => $movies->id, 'note_id' => $note->id])
        ->assertRedirect(route('notes.show', $note->id));

    expect($user->fresh()->active_realm_id)->toBe($movies->id);
    $this->actingAs($user->fresh())->get(route('notes.show', $note->id))->assertOk();
});

it('rejects a switch whose note id is not a UUID, such as a URL, and switches nothing', function () {
    $user = memberOfRealms(['Music', 'Movies']);
    $movies = Realm::firstWhere('name', 'Movies');

    $this->actingAs($user)->post('/realm', ['realm_id' => $movies->id, 'note_id' => 'https://example.test/'])
        ->assertSessionHasErrors('note_id');

    expect($user->fresh()->active_realm_id)->toBeNull();
});

it('answers 403 for a note switch to a realm the user is no member of, and switches nothing', function () {
    $user = memberOfRealms(['Music']);
    $foreign = Realm::factory()->create();
    $note = Note::factory()->create(['realm_id' => $foreign->id]);

    $this->actingAs($user)->post('/realm', ['realm_id' => $foreign->id, 'note_id' => $note->id])
        ->assertForbidden();

    expect($user->fresh()->active_realm_id)->toBeNull();
});

it('keeps the switcher form with its select and submit in the header', function () {
    $this->actingAs(memberOfRealms(['Music', 'Movies']))->get('/')
        ->assertOk()
        ->assertSee('data-realm-switch-form', false)
        ->assertSee('data-realm-switch-select', false)
        ->assertSee('data-realm-switch-submit', false);
});
