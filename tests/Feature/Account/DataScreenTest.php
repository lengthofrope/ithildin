<?php

use App\Models\Note;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->withoutVite());

it('sends a guest to the sign-in screen instead of Account › Data', function () {
    $this->get('/account/data')->assertRedirect('/login');
});

it('lists the notes the user authored in each realm, shared and private, newest first, each linking to its note', function () {
    $user = User::factory()->create();
    $family = Realm::factory()->create(['name' => 'Family']);
    $work = Realm::factory()->create(['name' => 'Work']);
    app(MembershipManager::class)->add($user, $family, RealmRole::Contributor);
    app(MembershipManager::class)->add($user, $work, RealmRole::ReaderAll);

    $older = Note::factory()->create([
        'realm_id' => $family->id,
        'author_id' => $user->id,
        'text' => 'Older family note',
        'created_at' => now()->subDays(2),
    ]);
    $newer = Note::factory()->private()->create([
        'realm_id' => $family->id,
        'author_id' => $user->id,
        'text' => 'Newer private family note',
        'created_at' => now()->subDay(),
    ]);
    $workNote = Note::factory()->create([
        'realm_id' => $work->id,
        'author_id' => $user->id,
        'text' => 'Work note',
    ]);

    $this->actingAs($user)->get('/account/data')
        ->assertOk()
        ->assertSeeText('Family')
        ->assertSeeText('Work')
        ->assertSeeText('Older family note')
        ->assertSeeText('Newer private family note')
        ->assertSeeText('Work note')
        ->assertSee('href="'.route('notes.show', $older->id).'"', false)
        ->assertSee('href="'.route('notes.show', $newer->id).'"', false)
        ->assertSee('name="note_id" value="'.$workNote->id.'"', false)
        ->assertSeeInOrder(['Newer private family note', 'Older family note']);
});

it('does not list notes the user did not author, even in a realm they are a member of', function () {
    $user = User::factory()->create();
    $realm = Realm::factory()->create(['name' => 'Family']);
    app(MembershipManager::class)->add($user, $realm, RealmRole::RealmAdmin);
    Note::factory()->create([
        'realm_id' => $realm->id,
        'author_id' => User::factory()->create()->id,
        'text' => 'Someone elses note',
    ]);

    $this->actingAs($user)->get('/account/data')
        ->assertOk()
        ->assertDontSeeText('Someone elses note')
        ->assertSeeText('No notes of yours in Family yet.');
});

it('does not list a realm the user was removed from, while their notes in it remain', function () {
    $user = User::factory()->create();
    $kept = Realm::factory()->create(['name' => 'Kept']);
    $removed = Realm::factory()->create(['name' => 'Removed']);
    app(MembershipManager::class)->add($user, $kept, RealmRole::Contributor);
    app(MembershipManager::class)->add($user, $removed, RealmRole::Contributor);
    Note::factory()->create([
        'realm_id' => $removed->id,
        'author_id' => $user->id,
        'text' => 'Left behind in the removed realm',
    ]);
    RealmMembership::where('user_id', $user->id)->where('realm_id', $removed->id)->delete();

    $this->actingAs($user)->get('/account/data')
        ->assertOk()
        ->assertSeeText('Kept')
        ->assertDontSeeText('Removed')
        ->assertDontSeeText('Left behind in the removed realm');

    expect(Note::where('author_id', $user->id)->where('realm_id', $removed->id)->exists())->toBeTrue();
});

it('shows an empty state per realm for a member without notes', function () {
    $user = User::factory()->create();
    $family = Realm::factory()->create(['name' => 'Family']);
    $work = Realm::factory()->create(['name' => 'Work']);
    app(MembershipManager::class)->add($user, $family, RealmRole::Contributor);
    app(MembershipManager::class)->add($user, $work, RealmRole::Contributor);
    Note::factory()->create(['realm_id' => $work->id, 'author_id' => $user->id, 'text' => 'A work note']);

    $this->actingAs($user)->get('/account/data')
        ->assertOk()
        ->assertSeeText('No notes of yours in Family yet.')
        ->assertDontSeeText('No notes of yours in Work yet.');
});

it('shows only the realms the user is a member of, even for a global admin', function () {
    $admin = User::factory()->create(['is_global_admin' => true]);
    $member = Realm::factory()->create(['name' => 'Member realm']);
    $foreign = Realm::factory()->create(['name' => 'Foreign realm']);
    app(MembershipManager::class)->add($admin, $member, RealmRole::Contributor);

    $this->actingAs($admin)->get('/account/data')
        ->assertOk()
        ->assertSee('id="data-realm-'.$member->id.'"', false)
        ->assertDontSee('id="data-realm-'.$foreign->id.'"', false);
});

it('shows a page without notes and no realms as an empty state', function () {
    $this->actingAs(User::factory()->create())->get('/account/data')
        ->assertOk()
        ->assertSeeText('You are not a member of any realm yet.');
});

it('links Account › Data next to Account › Security in the navigation and marks it on its own page', function () {
    $user = User::factory()->create();

    $html = $this->actingAs($user)->get('/account/data')->assertOk()->getContent();

    expect($html)
        ->toMatch('/href="[^"]*\/account\/data"\s+aria-current="page"/')
        ->toMatch('/href="[^"]*\/account\/security"(?!\s+aria-current)/');
});

it('renders without inline styles, event handlers or scripts', function () {
    $user = User::factory()->create();
    $realm = Realm::factory()->create(['name' => 'Family']);
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);
    Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id]);

    $html = $this->actingAs($user)->get('/account/data')->assertOk()->getContent();

    expect($html)
        ->not->toContain('style="')
        ->not->toContain('onclick=')
        ->not->toContain('<script');
});

it('links a note of the active realm plainly and a note of another member realm through a switch form', function () {
    $user = User::factory()->create();
    $family = Realm::factory()->create(['name' => 'Family']);
    $work = Realm::factory()->create(['name' => 'Work']);
    app(MembershipManager::class)->add($user, $family, RealmRole::Contributor);
    app(MembershipManager::class)->add($user, $work, RealmRole::Contributor);
    $this->actingAs($user)->post('/realm', ['realm_id' => $family->id]);
    $familyNote = Note::factory()->create(['realm_id' => $family->id, 'author_id' => $user->id, 'text' => 'Family note']);
    $workNote = Note::factory()->create(['realm_id' => $work->id, 'author_id' => $user->id, 'text' => 'Work note']);

    $html = $this->actingAs($user)->get('/account/data')->assertOk()->getContent();

    expect($html)
        ->toContain('href="'.route('notes.show', $familyNote->id).'"')
        ->not->toContain('href="'.route('notes.show', $workNote->id).'"')
        ->toContain('action="'.route('realm.switch').'"')
        ->toContain('<input type="hidden" name="realm_id" value="'.$work->id.'">')
        ->toContain('<input type="hidden" name="note_id" value="'.$workNote->id.'">')
        ->toContain('<button class="notes__link" type="submit">');
});

it('styles each realm as its own section with a heading that is not the page title', function () {
    $user = User::factory()->create();
    $family = Realm::factory()->create(['name' => 'Family']);
    app(MembershipManager::class)->add($user, $family, RealmRole::Contributor);
    Note::factory()->create(['realm_id' => $family->id, 'author_id' => $user->id, 'text' => 'Family note']);

    $html = $this->actingAs($user)->get('/account/data')->assertOk()->getContent();

    expect($html)
        ->toMatch('/<section class="account-data__realm" aria-labelledby="data-realm-'.$family->id.'">/')
        ->toMatch('/<h2 id="data-realm-'.$family->id.'" class="account-data__heading">Family<\/h2>/')
        ->not->toContain('<h2 id="data-realm-'.$family->id.'" class="shell__title"');
});
