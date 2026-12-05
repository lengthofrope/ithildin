<?php

use App\Models\Note;
use App\Models\NoteEmbedding;
use App\Notes\EmbeddingStatus;
use Illuminate\Support\Facades\DB;
use App\Notes\NoteCapture;
use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->withoutVite());

/**
 * A member with an active realm.
 *
 * @return array{0: User, 1: Realm}
 */
function listMember(string $realmName = 'Family'): array
{
    $user = User::factory()->create();
    $realm = Realm::factory()->create(['name' => $realmName]);
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    return [$user->refresh(), $realm];
}

it('shows the capture form with the active realm on the home page', function () {
    [$user] = listMember('Family');

    $this->actingAs($user)->get('/')
        ->assertOk()
        ->assertSee('data-capture-form', false)
        ->assertSee('name="text"', false)
        ->assertSee('name="visibility"', false)
        ->assertSee('data-realm-id="'.$user->active_realm_id.'"', false)
        ->assertSeeText('Family')
        ->assertSeeText('Save note');
});

it('limits the capture textarea to the maximum note length', function () {
    [$user] = listMember();

    $this->actingAs($user)->get('/')
        ->assertSee('maxlength="'.NoteCapture::MAX_LENGTH.'"', false);
});

it('posts the form without JavaScript to the notes endpoint with a CSRF token', function () {
    [$user] = listMember();

    $this->actingAs($user)->get('/')
        ->assertSee('action="'.route('notes.store').'"', false)
        ->assertSee('method="POST"', false)
        ->assertSee('name="_token"', false);
});

it('marks the capture form with the signed-in user id', function () {
    [$user] = listMember('Family');

    $this->actingAs($user)->get('/')
        ->assertSee('data-user-id="'.$user->id.'"', false);
});

it('does not show the capture form to a guest', function () {
    $this->get('/')->assertOk()->assertDontSee('data-capture-form', false);
});

it('asks a user without a realm to choose one instead of showing the form', function () {
    $this->actingAs(User::factory()->create())->get('/')
        ->assertOk()
        ->assertDontSee('data-capture-form', false);
});

it('lists the five newest visible notes of the active realm as recent notes', function () {
    [$user, $realm] = listMember();
    $other = User::factory()->create();

    foreach (range(1, 6) as $number) {
        Note::factory()->create([
            'realm_id' => $realm->id,
            'author_id' => $other->id,
            'text' => "Shared note number {$number}",
            'created_at' => now()->subMinutes(10 - $number),
        ]);
    }

    $this->actingAs($user)->get('/')
        ->assertSeeText('Shared note number 6')
        ->assertSeeText('Shared note number 2')
        ->assertDontSeeText('Shared note number 1');
});

it('never lists another realm or another user\'s private note', function () {
    [$user, $realm] = listMember();
    $other = User::factory()->create();
    Note::factory()->create(['realm_id' => Realm::factory()->create()->id, 'author_id' => $other->id, 'text' => 'Foreign realm note']);
    Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $other->id, 'text' => 'Secret of someone else']);
    Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $user->id, 'text' => 'My own secret']);

    $this->actingAs($user)->get('/notes')
        ->assertOk()
        ->assertDontSeeText('Foreign realm note')
        ->assertDontSeeText('Secret of someone else')
        ->assertSeeText('My own secret')
        ->assertSee('data-private-note', false);
});

it('lists notes newest first with excerpt, author and date, paginated', function () {
    [$user, $realm] = listMember();
    $author = User::factory()->create(['username' => 'noor']);

    foreach (range(1, 30) as $number) {
        Note::factory()->create([
            'realm_id' => $realm->id,
            'author_id' => $author->id,
            'text' => str_repeat('long ', 80)."ending {$number}",
            'created_at' => now()->subMinutes(100 - $number),
        ]);
    }

    $response = $this->actingAs($user)->get('/notes');

    $response->assertOk()
        ->assertSeeText('noor')
        ->assertSee('<time', false)
        ->assertDontSeeText('ending 30')
        ->assertSee('page=2', false);
    expect(strlen($response->getContent()))->toBeLessThan(120000);

    $this->actingAs($user)->get('/notes?page=2')->assertOk();
});

it('puts the newest note first on the notes page', function () {
    [$user, $realm] = listMember();
    Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id, 'text' => 'Older note', 'created_at' => now()->subDay()]);
    Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id, 'text' => 'Newer note', 'created_at' => now()]);

    $this->actingAs($user)->get('/notes')->assertSeeInOrder(['Newer note', 'Older note']);
});

it('orders notes created in the same second by creation, newest first, on Home and the notes page', function () {
    [$user, $realm] = listMember();
    $this->freezeTime();
    DB::statement('SET LOCAL enable_indexscan = off');
    DB::statement('SET LOCAL enable_bitmapscan = off');
    DB::statement('SET LOCAL enable_indexonlyscan = off');

    foreach (range(1, 5) as $number) {
        Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id, 'text' => "Same second note {$number}"]);
    }

    foreach (['/', '/notes'] as $path) {
        $this->actingAs($user)->get($path)->assertSeeInOrder([
            'Same second note 5', 'Same second note 4', 'Same second note 3', 'Same second note 2', 'Same second note 1',
        ]);
    }
});

it('requires authentication for the notes page', function () {
    $this->get('/notes')->assertRedirect('/login');
});

it('marks the capture page without inline styles, handlers or scripts', function () {
    [$user] = listMember();

    $html = $this->actingAs($user)->get('/')->getContent();

    expect($html)->not->toMatch('/\sstyle\s*=/i')
        ->and($html)->not->toMatch('/\son[a-z]+\s*=/i')
        ->and($html)->not->toMatch('/<script(?![^>]*\ssrc=)/i');
});

it('shows Embedding for a note without a status row, Searchable when embedded and Failed when failed', function () {
    [$user, $realm] = listMember();
    $pending = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id, 'text' => 'Pending note']);
    $embedded = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id, 'text' => 'Embedded note']);
    $failed = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id, 'text' => 'Failed note']);
    NoteEmbedding::create(['note_id' => $embedded->id, 'realm_id' => $realm->id, 'status' => EmbeddingStatus::Embedded]);
    NoteEmbedding::create(['note_id' => $failed->id, 'realm_id' => $realm->id, 'status' => EmbeddingStatus::Failed]);

    foreach (['/notes', '/'] as $path) {
        $this->actingAs($user)->get($path)
            ->assertOk()
            ->assertSeeInOrder(['Failed note', 'Failed', 'Embedded note', 'Searchable', 'Pending note', 'Embedding']);
    }
});

it('loads the embedding statuses of the listed notes in one query', function () {
    [$user, $realm] = listMember();
    foreach (range(1, 5) as $number) {
        $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id, 'created_at' => now()->subMinutes($number)]);
        NoteEmbedding::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'status' => EmbeddingStatus::Embedded]);
    }

    DB::enableQueryLog();
    $this->actingAs($user)->get('/notes')->assertOk();
    $statusQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'note_embeddings'));

    expect($statusQueries)->toHaveCount(1);
});

it('links every listed note to its note page on Home and the notes page', function () {
    [$user, $realm] = listMember();
    $notes = Note::factory()->count(3)->create(['realm_id' => $realm->id, 'author_id' => $user->id]);

    foreach (['/', '/notes'] as $path) {
        $response = $this->actingAs($user)->get($path)->assertOk();

        foreach ($notes as $note) {
            $response->assertSee('href="'.route('notes.show', $note->id).'"', false);
        }
    }
});
