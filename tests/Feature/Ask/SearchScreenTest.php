<?php

use App\Graph\GraphSchema;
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

require_once __DIR__.'/../../Fixtures/querying/graph.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    config()->set('ithildin.retrieval', ['top_k' => 5, 'min_similarity' => 0.1, 'fallback_context_size' => 8192]);
    $this->realm = Realm::factory()->create(['name' => 'Family']);
    $this->member = User::factory()->create();
    app(MembershipManager::class)->add($this->member, $this->realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($this->member, $this->realm);
    $this->member->refresh();
    $this->note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->member->id, 'text' => 'Anna likes Portishead.']);
    app(NoteEmbedder::class)->embed($this->note);
    queryingWrite($this->note, ['p-anna' => ['Person', 'Anna'], 'a-ph' => ['Artist', 'Portishead']], [['LIKES', 'p-anna', 'a-ph']]);
});

it('lists matching entities and notes with links while the query model is down', function () {
    $this->fakeModels()->failWith(new ModelTimeout('down'));

    $this->actingAs($this->member)->get('/search?q=Anna')
        ->assertOk()
        ->assertSeeText('Anna')
        ->assertSee('href="'.route('graph.people.show', 'p-anna').'"', false)
        ->assertSee('href="'.url('/notes/'.$this->note->id).'"', false)
        ->assertSeeText('Anna likes Portishead.');
});

it('shows the plain form without a query and says when nothing matches', function () {
    $this->actingAs($this->member)->get('/search')->assertOk()->assertSee('name="q"', false);
    $this->actingAs($this->member)->get('/search?q=zzzzqqqq')->assertOk()->assertSeeText('Nothing found');
});

it('rejects an over-long query and redirects guests', function () {
    $this->get('/search?q=a')->assertRedirect('/login');
    $this->actingAs($this->member)->getJson('/search?q='.str_repeat('a', 501))->assertStatus(422);
});
