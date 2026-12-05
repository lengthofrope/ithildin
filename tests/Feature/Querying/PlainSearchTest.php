<?php

use App\Graph\GraphSchema;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteEmbedder;
use App\Querying\PlainSearch;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../Fixtures/querying/graph.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    config()->set('ithildin.retrieval', ['top_k' => 5, 'min_similarity' => 0.1, 'fallback_context_size' => 8192]);
    $this->realm = Realm::factory()->create();
    $this->member = User::factory()->create();
    app(MembershipManager::class)->add($this->member, $this->realm, RealmRole::Contributor);
    $this->note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->member->id, 'text' => 'Portishead played Dummy live.']);
    app(NoteEmbedder::class)->embed($this->note);
    queryingWrite($this->note, ['a-ph' => ['Artist', 'Portishead'], 'w-dummy' => ['Work', 'Dummy']], [['MADE', 'a-ph', 'w-dummy']]);
});

it('returns entities and notes while the query client fails, without any chat call', function () {
    $this->fakeModels()->failWith(new ModelTimeout('the query model is down'));

    $found = app(PlainSearch::class)->search($this->member, $this->realm, 'Portishead');

    expect(array_column($found['entities'], 'id'))->toBe(['a-ph'])
        ->and($found['entities'][0])->toMatchArray(['label' => 'Artist', 'name' => 'Portishead', 'origin' => 'user'])
        ->and(array_column($found['notes'], 'id'))->toBe([$this->note->id])
        ->and($found['notes'][0]['excerpt'])->toBe('Portishead played Dummy live.')
        ->and($this->fakeModels()->chatRequests())->toBe([])
        ->and($this->fakeModels()->toolChatRequests())->toBe([]);
});

it('still returns fulltext notes and entities when the embeddings fail', function () {
    $this->fakeModels()->failEmbeddingsWith(new ModelTimeout('no embeddings'));

    $found = app(PlainSearch::class)->search($this->member, $this->realm, 'Dummy');

    expect(array_column($found['entities'], 'id'))->toBe(['w-dummy'])
        ->and(array_column($found['notes'], 'id'))->toBe([$this->note->id]);
});

it('shows a member of another realm nothing', function () {
    $outsider = User::factory()->create();
    $otherRealm = Realm::factory()->create();
    app(MembershipManager::class)->add($outsider, $otherRealm, RealmRole::Contributor);

    expect(app(PlainSearch::class)->search($outsider, $otherRealm, 'Portishead'))->toBe(['entities' => [], 'notes' => []]);
});
