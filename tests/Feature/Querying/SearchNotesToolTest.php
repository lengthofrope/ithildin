<?php

use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteEmbedder;
use App\Querying\ToolContext;
use App\Querying\Tools\SearchNotes;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use App\Retrieval\NoteFulltextSearch;
use App\Retrieval\NoteHit;
use App\Retrieval\NoteSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    config()->set('ithildin.retrieval', ['top_k' => 5, 'min_similarity' => 0.3]);
    $this->realm = Realm::factory()->create();
    $this->member = User::factory()->create();
    app(MembershipManager::class)->add($this->member, $this->realm, RealmRole::Contributor);
    $this->context = new ToolContext($this->member, $this->realm);
});

/**
 * Capture and embed shared notes of the test member in the test realm, in the given order.
 *
 * @return list<Note>
 */
function searchToolNotes(string ...$texts): array
{
    return array_map(function (string $text): Note {
        $note = Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => test()->member->id, 'text' => $text]);
        app(NoteEmbedder::class)->embed($note);

        return $note;
    }, $texts);
}

/**
 * Words that dilute a note's embedding without matching any question of these tests.
 */
function searchToolFiller(int $count): string
{
    return implode(' ', array_map(fn (int $i): string => "filler{$i}", range(1, $count)));
}

/**
 * Decode a tool payload.
 *
 * @return array<string, mixed>
 */
function searchToolPayload(string $payload): array
{
    return json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
}

it('describes itself as search_notes with a required query', function () {
    $tool = app(SearchNotes::class);

    expect($tool->name())->toBe('search_notes')
        ->and($tool->description())->not->toBeEmpty()
        ->and($tool->parameters()['required'])->toBe(['query'])
        ->and($tool->parameters()['properties']['query']['type'])->toBe('string');
});

it('refuses a missing query with an error naming the field', function () {
    $result = app(SearchNotes::class)->run($this->context, []);

    expect($result->error)->toBeTrue()->and($result->payload)->toContain('query');
});

it('merges the vector and fulltext rankings by reciprocal rank fusion and keeps notes found by one method only', function () {
    [$exact, $repeated, $fulltextOnly, $vectorOnly] = searchToolNotes(
        'Anna Utrecht',
        'Utrecht Utrecht Utrecht Anna Anna Anna '.searchToolFiller(6),
        'Utrecht Utrecht Anna '.searchToolFiller(50),
        'Anna lives here',
    );
    $vector = array_map(fn (NoteHit $hit): string => $hit->noteId, app(NoteSearch::class)->search($this->member, $this->realm, 'anna utrecht'));
    $fulltext = app(NoteFulltextSearch::class)->search($this->member, $this->realm, 'anna utrecht');

    $result = app(SearchNotes::class)->run($this->context, ['query' => 'anna utrecht']);

    expect($vector)->toBe([$exact->id, $repeated->id, $vectorOnly->id])
        ->and($fulltext)->toBe([$repeated->id, $fulltextOnly->id, $exact->id])
        ->and($result->error)->toBeFalse()
        ->and(array_column(searchToolPayload($result->payload)['notes'], 'id'))->toBe([$repeated->id, $exact->id, $fulltextOnly->id, $vectorOnly->id]);
});

it('returns id, excerpt and date per note and cites the same notes', function () {
    [$note] = searchToolNotes('Anna lives in Utrecht');

    $result = app(SearchNotes::class)->run($this->context, ['query' => 'Anna lives in Utrecht']);
    $expected = ['id' => $note->id, 'excerpt' => 'Anna lives in Utrecht', 'created_at' => $note->created_at->toIso8601String()];

    expect(searchToolPayload($result->payload))->toBe(['notes' => [$expected]])
        ->and($result->notes)->toBe([$expected]);
});

it('takes the best matching chunk as the excerpt of a long note found by vector search', function () {
    config()->set('ithildin.chunking', ['size' => 50, 'overlap' => 10]);
    $text = str_repeat('The garden needs water. ', 6).'Anna lives in Utrecht';
    searchToolNotes($text);

    $excerpt = searchToolPayload(app(SearchNotes::class)->run($this->context, ['query' => 'Anna lives in Utrecht'])->payload)['notes'][0]['excerpt'];

    expect($excerpt)->toContain('Anna lives in Utrecht')->not->toStartWith('The garden needs water. The garden');
});

it('takes the start of the text, cut short, as the excerpt of a note found by fulltext search only', function () {
    $text = 'Utrecht Utrecht Anna '.searchToolFiller(80);
    searchToolNotes($text);

    $excerpt = searchToolPayload(app(SearchNotes::class)->run($this->context, ['query' => 'anna utrecht'])->payload)['notes'][0]['excerpt'];

    expect($excerpt)->toBe(mb_substr($text, 0, SearchNotes::EXCERPT_CHARS).'…');
});

it('returns at most top_k notes', function () {
    config()->set('ithildin.retrieval.top_k', 2);
    searchToolNotes('Utrecht one', 'Utrecht two', 'Utrecht three');

    expect(searchToolPayload(app(SearchNotes::class)->run($this->context, ['query' => 'utrecht'])->payload)['notes'])->toHaveCount(2);
});

it('returns the fulltext ranking alone and says so when the question cannot be embedded', function () {
    [$note] = searchToolNotes('Anna lives in Utrecht');
    $this->fakeModels()->failEmbeddingsWith(new ModelTimeout('slow'), EmbeddingPurpose::Query);

    $result = app(SearchNotes::class)->run($this->context, ['query' => 'utrecht']);
    $payload = searchToolPayload($result->payload);

    expect($result->error)->toBeFalse()
        ->and(array_key_first($payload))->toBe('note')
        ->and($payload['note'])->toContain('fulltext')
        ->and(array_column($payload['notes'], 'id'))->toBe([$note->id]);
});

it('returns only notes the caller may see, never withdrawn ones or other realms', function (?RealmRole $role, bool $globalAdmin, array $visible) {
    ['user' => $user, 'realm' => $realm, 'notes' => $notes] = roleMatrixScene($role, $globalAdmin);
    $withdrawn = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id]);
    foreach ([...$notes, $withdrawn] as $note) {
        DB::table('notes')->where('id', $note->id)->update(['text' => 'Probe word']);
        app(NoteEmbedder::class)->embed($note->fresh());
    }
    DB::table('notes')->where('id', $withdrawn->id)->update(['withdrawn_at' => now()]);
    config()->set('ithildin.retrieval.top_k', 10);

    $result = app(SearchNotes::class)->run(new ToolContext($user, $realm), ['query' => 'probe word']);
    $ids = array_column(searchToolPayload($result->payload)['notes'], 'id');

    expect(roleMatrixKinds($notes, $ids))->toBe(collect($visible)->sort()->values()->all())
        ->and(array_column($result->notes, 'id'))->toBe($ids);
})->with('role matrix');

it('fills top_k with visible notes when the best vector hit is a stale chunk of a withdrawn note', function () {
    config()->set('ithildin.retrieval.top_k', 3);
    [$withdrawn, $first, $second, $third] = searchToolNotes('Anna Utrecht', 'Anna Utrecht Utrecht', 'Anna lives in Utrecht', 'Utrecht Anna today');
    DB::table('notes')->where('id', $withdrawn->id)->update(['withdrawn_at' => now()]);
    $vector = array_map(fn (NoteHit $hit): string => $hit->noteId, app(NoteSearch::class)->search($this->member, $this->realm, 'anna utrecht', 3));

    $ids = array_column(searchToolPayload(app(SearchNotes::class)->run($this->context, ['query' => 'anna utrecht'])->payload)['notes'], 'id');

    expect($vector[0])->toBe($withdrawn->id)
        ->and($ids)->toHaveCount(3)
        ->and($ids)->toEqualCanonicalizing([$first->id, $second->id, $third->id]);
});
