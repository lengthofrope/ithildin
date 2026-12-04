<?php

use App\ModelProviders\Exceptions\ModelTimeout;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteEmbedder;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->withoutVite();
    config()->set('ithildin.retrieval', ['top_k' => 5, 'min_similarity' => 0.2]);
    $this->realm = Realm::factory()->create(['name' => 'Family']);
    $this->member = User::factory()->create();
    app(MembershipManager::class)->add($this->member, $this->realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($this->member, $this->realm);
    $this->member->refresh();
});

/**
 * Capture and embed a shared note in the test realm.
 */
function askScreenNote(string $text, string $createdAt = '2026-03-12 10:00:00'): Note
{
    $note = Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => test()->member->id, 'text' => $text, 'created_at' => $createdAt]);
    app(NoteEmbedder::class)->embed($note);

    return $note;
}

it('shows the question field for the active realm and the realm with the model location in the header', function () {
    $this->actingAs($this->member)->get('/ask')
        ->assertOk()
        ->assertSee('name="question"', false)
        ->assertSeeText('Ask the Family realm')
        ->assertSeeText('Family · local');
});

it('makes the Ask navigation item a live link', function () {
    $this->actingAs($this->member)->get('/ask')
        ->assertSee('href="'.route('ask.show').'"', false);
});

it('answers with the cited notes as sources showing date and excerpt and linking to each note', function () {
    $anna = askScreenNote('Anna lives in Utrecht', '2026-03-12 10:00:00');
    askScreenNote('The garden needs water');
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Anna lives in Utrecht.', 'cited_note_ids' => [$anna->id]]));

    $this->actingAs($this->member)->post('/ask', ['question' => 'Where does Anna live in Utrecht'])
        ->assertOk()
        ->assertSeeText('Anna lives in Utrecht.')
        ->assertSeeText('Sources')
        ->assertSeeText('12 Mar 2026')
        ->assertSee('href="'.url('/notes/'.$anna->id).'"', false)
        ->assertDontSeeText('The garden needs water');
});

it('says no matching notes were found without calling the query model', function () {
    $this->actingAs($this->member)->post('/ask', ['question' => 'Where does Anna live'])
        ->assertOk()
        ->assertSeeText('No matching notes found')
        ->assertDontSeeText('Sources');

    expect($this->fakeModels()->chatRequests())->toBe([]);
});

it('says the question could not be answered when the query model fails', function () {
    askScreenNote('Anna lives in Utrecht');
    $this->fakeModels()->failWith(new ModelTimeout('slow'));

    $this->actingAs($this->member)->post('/ask', ['question' => 'Where does Anna live in Utrecht'])
        ->assertOk()
        ->assertSeeText('Could not answer')
        ->assertDontSeeText('Sources');
});

it('rejects a missing, non-string or over-long question with a field error', function (mixed $question) {
    $this->actingAs($this->member)->postJson('/ask', ['question' => $question])
        ->assertStatus(422)
        ->assertJsonValidationErrors('question');

    expect($this->fakeModels()->chatRequests())->toBe([]);
})->with([
    'missing' => [null],
    'array' => [['a']],
    'too long' => [str_repeat('a', 2001)],
]);

it('accepts a question of exactly 2000 characters', function () {
    $this->actingAs($this->member)->postJson('/ask', ['question' => str_repeat('a', 2000)])
        ->assertOk();
});

it('redirects guests to sign in', function () {
    $this->get('/ask')->assertRedirect('/login');
    $this->post('/ask', ['question' => 'x'])->assertRedirect('/login');
});

it('shows an Ask card on Home that posts the question to the Ask screen', function () {
    $this->actingAs($this->member)->get('/')
        ->assertOk()
        ->assertSee('action="'.route('ask.store').'"', false)
        ->assertSee('name="question"', false)
        ->assertSee('maxlength="2000"', false)
        ->assertSee('Ask the Family realm');
});

it('shows the field error on Home when a question posted from Home is rejected', function () {
    $this->actingAs($this->member)->from('/')->followingRedirects()->post('/ask', ['question' => '   '])
        ->assertOk()
        ->assertSee('id="home-ask-error"', false);
});

it('shows no Ask card on Home to a user without a realm', function () {
    $this->actingAs(User::factory()->create())->get('/')
        ->assertOk()
        ->assertDontSee('name="question"', false);
});
