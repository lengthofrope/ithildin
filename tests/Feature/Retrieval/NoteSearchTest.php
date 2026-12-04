<?php

use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\ModelRole;
use App\Models\ModelProvider;
use App\Models\Note;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use App\Models\User;
use App\Notes\NoteEmbedder;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use App\Retrieval\NoteHit;
use App\Retrieval\NoteSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    config()->set('ithildin.retrieval', ['top_k' => 5, 'min_similarity' => 0.2]);
    $this->realm = Realm::factory()->create();
    $this->member = User::factory()->create();
    app(MembershipManager::class)->add($this->member, $this->realm, RealmRole::Contributor);
});

/**
 * Capture and embed shared notes of the test member in the test realm, in the given order.
 *
 * @return list<Note>
 */
function embeddedSearchNotes(string ...$texts): array
{
    return array_map(function (string $text): Note {
        $note = Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => test()->member->id, 'text' => $text]);
        app(NoteEmbedder::class)->embed($note);

        return $note;
    }, $texts);
}

/**
 * The note ids of the hits, in order.
 *
 * @param list<NoteHit> $hits
 * @return list<string>
 */
function searchHitIds(array $hits): array
{
    return array_map(fn (NoteHit $hit): string => $hit->noteId, $hits);
}

it('ranks the notes by cosine similarity to the question, with the score and the matching chunk', function () {
    [$exact, $partial] = embeddedSearchNotes('Anna lives in Utrecht', 'Anna moved to Utrecht last spring');

    $hits = app(NoteSearch::class)->search($this->member, $this->realm, 'Anna lives in Utrecht');

    expect(searchHitIds($hits))->toBe([$exact->id, $partial->id])
        ->and($hits[0]->score)->toEqualWithDelta(1.0, 0.0001)
        ->and($hits[1]->score)->toBeLessThan(1.0)->toBeGreaterThan(0.2)
        ->and($hits[0]->chunkPosition)->toBe(0)
        ->and($hits[0]->chunkStart)->toBe(0)
        ->and($hits[0]->chunkLength)->toBe(mb_strlen('Anna lives in Utrecht'));
});

it('leaves out notes below the similarity threshold, scored as plain cosine', function () {
    [$match] = embeddedSearchNotes('Anna lives in Utrecht', 'The garden needs water');

    $hits = app(NoteSearch::class)->search($this->member, $this->realm, 'Where does Anna live');

    expect(searchHitIds($hits))->toBe([$match->id]);
});

it('finds nothing when no note reaches the threshold', function () {
    embeddedSearchNotes('The garden needs water', 'Bake bread on Sunday');

    expect(app(NoteSearch::class)->search($this->member, $this->realm, 'Anna lives in Utrecht'))->toBe([]);
});

it('returns a long note once, with its best matching chunk', function () {
    config()->set('ithildin.chunking', ['size' => 50, 'overlap' => 10]);
    config()->set('ithildin.retrieval.min_similarity', 0.0);
    $text = str_repeat('The garden needs water. ', 4).'Anna lives in Utrecht';
    [$note] = embeddedSearchNotes($text);

    $hits = app(NoteSearch::class)->search($this->member, $this->realm, 'Anna lives in Utrecht');

    expect(searchHitIds($hits))->toBe([$note->id])
        ->and($hits[0]->chunkPosition)->toBeGreaterThan(0)
        ->and(mb_substr($text, $hits[0]->chunkStart, $hits[0]->chunkLength))->toContain('Anna lives in Utrecht');
});

it('limits the result to k notes, not k chunks', function () {
    config()->set('ithildin.chunking', ['size' => 50, 'overlap' => 10]);
    [$repeated, $close] = embeddedSearchNotes(
        str_repeat('Anna lives in Utrecht. ', 6),
        'Anna lives in Utrecht now',
        'Anna lives somewhere',
    );

    $hits = app(NoteSearch::class)->search($this->member, $this->realm, 'Anna lives in Utrecht', 2);

    expect(searchHitIds($hits))->toBe([$repeated->id, $close->id]);
});

it('finds nothing for a user who may not be in the realm', function () {
    embeddedSearchNotes('Anna lives in Utrecht');

    expect(app(NoteSearch::class)->search(User::factory()->create(), $this->realm, 'Anna lives in Utrecht'))->toBe([]);
});

it('takes k from the retrieval configuration when none is given', function () {
    config()->set('ithildin.retrieval.top_k', 1);
    [$exact] = embeddedSearchNotes('Anna lives in Utrecht', 'Anna lives in Utrecht now');

    expect(searchHitIds(app(NoteSearch::class)->search($this->member, $this->realm, 'Anna lives in Utrecht')))->toBe([$exact->id]);
});

it('embeds the question as a query with the realm embeddings model', function () {
    embeddedSearchNotes('Anna lives in Utrecht');

    app(NoteSearch::class)->search($this->member, $this->realm, 'Where does Anna live');

    $request = collect($this->fakeModels()->embedRequests())->last();
    expect($request['inputs'])->toBe(['Where does Anna live'])
        ->and($request['purpose'])->toBe(EmbeddingPurpose::Query);
});

/**
 * Capture and embed a shared note of the test member in another realm the member also belongs to.
 */
function embeddedNoteInOtherRealm(string $text): Note
{
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add(test()->member, $other, RealmRole::Contributor);
    $note = Note::factory()->create(['realm_id' => $other->id, 'author_id' => test()->member->id, 'text' => $text]);
    app(NoteEmbedder::class)->embed($note);

    return $note;
}

it('never returns a note from another realm, also when the realm has no notes of its own', function (bool $globalAdmin) {
    $user = $globalAdmin ? User::factory()->globalAdmin()->create() : $this->member;
    embeddedNoteInOtherRealm('Anna lives in Utrecht');

    expect(app(NoteSearch::class)->search($user, $this->realm, 'Anna lives in Utrecht'))->toBe([]);
})->with(['member of both realms' => false, 'global admin' => true]);

it('returns only the realm\'s own notes when another realm holds the exact question text', function (bool $globalAdmin) {
    $user = $globalAdmin ? User::factory()->globalAdmin()->create() : $this->member;
    embeddedNoteInOtherRealm('Anna lives in Utrecht');
    [$own] = embeddedSearchNotes('Anna moved to Utrecht last spring');

    expect(searchHitIds(app(NoteSearch::class)->search($user, $this->realm, 'Anna lives in Utrecht')))->toBe([$own->id]);
})->with(['member of both realms' => false, 'global admin' => true]);

/**
 * Capture and embed a private note of another member of the test realm, with that author returned alongside it.
 *
 * @return array{0: Note, 1: User}
 */
function embeddedPrivateNoteOfOtherMember(string $text): array
{
    $author = User::factory()->create();
    app(MembershipManager::class)->add($author, test()->realm, RealmRole::Contributor);
    $note = Note::factory()->private()->create(['realm_id' => test()->realm->id, 'author_id' => $author->id, 'text' => $text]);
    app(NoteEmbedder::class)->embed($note);

    return [$note, $author];
}

it('never returns another user\'s private note, also when it matches best', function () {
    embeddedPrivateNoteOfOtherMember('Anna lives in Utrecht');
    [$shared] = embeddedSearchNotes('Anna moved to Utrecht last spring');

    expect(searchHitIds(app(NoteSearch::class)->search($this->member, $this->realm, 'Anna lives in Utrecht')))->toBe([$shared->id]);
});

it('returns a private note first to its author and to a global admin', function (bool $globalAdmin) {
    [$private, $author] = embeddedPrivateNoteOfOtherMember('Anna lives in Utrecht');
    [$shared] = embeddedSearchNotes('Anna moved to Utrecht last spring');
    $user = $globalAdmin ? User::factory()->globalAdmin()->create() : $author;

    expect(searchHitIds(app(NoteSearch::class)->search($user, $this->realm, 'Anna lives in Utrecht')))->toBe([$private->id, $shared->id]);
})->with(['author' => false, 'global admin' => true]);

it('ignores chunks embedded with a model other than the realm\'s current one, also when they match best', function () {
    [$stale] = embeddedSearchNotes('Anna lives in Utrecht');
    $provider = ModelProvider::create(['name' => 'Other', 'driver' => 'ollama', 'base_url' => 'http://other:11434', 'enabled' => true, 'data_location' => 'local']);
    $current = ProviderModel::create(['model_provider_id' => $provider->id, 'name' => 'other-embed', 'embeddings' => true, 'dimensions' => config('ithildin.ollama.embedding_dimensions')]);
    RealmModelSetting::create(['realm_id' => $this->realm->id, 'role' => ModelRole::Embeddings, 'provider_model_id' => $current->id]);
    [$fresh] = embeddedSearchNotes('Anna moved to Utrecht last spring');

    $hits = app(NoteSearch::class)->search($this->member, $this->realm, 'Anna lives in Utrecht');

    expect(searchHitIds($hits))->toBe([$fresh->id])
        ->and($this->graph()->run('MATCH (k:NoteChunk {note_id: $id}) RETURN count(k) AS n', ['id' => $stale->id])->first()->get('n'))->toBe(1);
});

it('returns the same top-k ids in the same order after ithildin:rebuild-notes, ties included', function () {
    $notes = collect(['Anna lives in Utrecht', 'Anna lives in Utrecht', 'Anna lives in Utrecht', 'Anna moved to Utrecht last spring', 'Anna lives somewhere'])
        ->map(fn (string $text): Note => Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->member->id, 'text' => $text]));
    $notes->reverse()->each(fn (Note $note) => app(NoteEmbedder::class)->embed($note));
    $before = searchHitIds(app(NoteSearch::class)->search($this->member, $this->realm, 'Anna lives in Utrecht', 4));

    $this->artisan('ithildin:rebuild-notes')->assertSuccessful();

    expect($before)->toHaveCount(4)
        ->and(searchHitIds(app(NoteSearch::class)->search($this->member, $this->realm, 'Anna lives in Utrecht', 4)))->toBe($before);
});
