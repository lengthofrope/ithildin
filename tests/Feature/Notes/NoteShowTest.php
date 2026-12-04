<?php

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->realm = Realm::factory()->create(['name' => 'Family']);
    $this->member = showMember($this->realm);
});

/**
 * A realm member whose active realm is the given one.
 */
function showMember(Realm $realm, bool $admin = false): User
{
    $user = User::factory()->create(['is_global_admin' => $admin]);
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    return $user->refresh();
}

it('shows a shared note of the active realm with its text, author and date', function () {
    $author = showMember($this->realm);
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $author->id, 'text' => 'Dinner at the lake', 'created_at' => '2026-03-12 10:00:00']);

    $this->actingAs($this->member)->get('/notes/'.$note->id)
        ->assertOk()
        ->assertSeeText('Dinner at the lake')
        ->assertSeeText($author->username)
        ->assertSeeText('12 Mar 2026');
});

it('returns 404 for a note in another realm', function () {
    $other = Realm::factory()->create();
    $note = Note::factory()->create(['realm_id' => $other->id, 'author_id' => showMember($other)->id]);

    $this->actingAs($this->member)->get('/notes/'.$note->id)->assertNotFound();
});

it('returns 404 for another user\'s private note', function () {
    $author = showMember($this->realm);
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $author->id, 'visibility' => NoteVisibility::Private]);

    $this->actingAs($this->member)->get('/notes/'.$note->id)->assertNotFound();
});

it('shows a private note to its author', function () {
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->member->id, 'visibility' => NoteVisibility::Private, 'text' => 'My secret']);

    $this->actingAs($this->member)->get('/notes/'.$note->id)->assertOk()->assertSeeText('My secret');
});

it('shows a private note of another user to a global admin', function () {
    $author = showMember($this->realm);
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $author->id, 'visibility' => NoteVisibility::Private, 'text' => 'Hidden from members']);
    $admin = showMember($this->realm, true);

    $this->actingAs($admin)->get('/notes/'.$note->id)->assertOk()->assertSeeText('Hidden from members');
});

it('returns 404 for an unknown note', function () {
    $this->actingAs($this->member)->get('/notes/'.fake()->uuid())->assertNotFound();
});

it('returns 404 for an id that is not a UUID', function () {
    $this->actingAs($this->member)->get('/notes/not-a-uuid')->assertNotFound();
});

it('redirects guests to the login', function () {
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->member->id]);

    $this->get('/notes/'.$note->id)->assertRedirect('/login');
});
