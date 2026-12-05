<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionParser;
use App\Extraction\ExtractionReview;
use App\Extraction\ExtractionStatus;
use App\Extraction\Extractor;
use App\Extraction\ReviewDecisionRefused;
use App\Graph\GraphSchema;
use App\Graph\ManualEntry;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use App\Models\Note;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create(['name' => 'Bas']);
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($this->author, $this->realm);
    $entry = app(ManualEntry::class);
    $this->eva = $entry->addPerson($this->author, $this->realm, 'Eva')->payload['nodes'][0]['id'];
    $this->iris = $entry->addPerson($this->author, $this->realm, 'Iris')->payload['nodes'][0]['id'];
    $this->kim = $entry->addPerson($this->author, $this->realm, 'Kim')->payload['nodes'][0]['id'];
    $this->sisters = [
        ['id' => $this->eva, 'label' => 'Person', 'name' => 'Eva'],
        ['id' => $this->iris, 'label' => 'Person', 'name' => 'Iris'],
    ];
    $this->extraction = ambiguousExtraction($this->author, $this->realm, $this->sisters);
});

/**
 * Candidates as the lookup returns them: the given relational candidates of one phrase, and a name candidate.
 *
 * @param list<array{id: string, label: string, name: string}> $relations
 * @return list<array<string, mixed>>
 */
function ambiguousCandidates(array $relations, bool $ambiguous): array
{
    return [
        ...array_map(fn (array $node) => [...$node, 'score' => 1.0, 'role' => 'relation', 'phrase' => 'my sister', 'ambiguous' => $ambiguous, 'options' => $ambiguous ? $relations : null], $relations),
        ['id' => 'genre-jazz', 'label' => 'Genre', 'name' => 'jazz', 'score' => 0.016, 'role' => 'name', 'phrase' => null, 'ambiguous' => false, 'options' => null],
    ];
}

/**
 * A model response proposing that the person with the candidate id likes jazz.
 */
function sisterLikesJazz(string $personId): array
{
    return [
        'nodes' => [
            ['key' => 's', 'id' => $personId, 'label' => 'Person', 'properties' => ['name' => 'Eva']],
            ['key' => 'j', 'id' => 'genre-jazz', 'label' => 'Genre', 'properties' => ['name' => 'jazz']],
        ],
        'edges' => [['from' => 's', 'type' => 'LIKES', 'to' => 'j', 'valid_from' => null, 'confidence' => 0.8]],
        'new_types' => [],
    ];
}

/**
 * A proposed extraction of "my sister likes cats": the sister node with the given options, a genre and the edge between them.
 *
 * @param list<array{id: string, label: string, name: string}> $options
 */
function ambiguousExtraction(User $author, Realm $realm, array $options): Extraction
{
    $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id, 'origin' => NoteOrigin::Capture, 'text' => 'my sister likes trip-hop']);
    $extraction = Extraction::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'status' => ExtractionStatus::Proposed]);

    foreach ([
        ['kind' => 'node', 'key' => 's', 'proposal' => ['label' => 'Person', 'properties' => ['name' => 'Eva']], 'options' => $options],
        ['kind' => 'node', 'key' => 'g', 'proposal' => ['label' => 'Genre', 'properties' => ['name' => 'Trip-hop']]],
        ['kind' => 'edge', 'key' => 's-LIKES->g', 'proposal' => ['from' => 's', 'type' => 'LIKES', 'to' => 'g', 'valid_from' => null], 'confidence' => 0.8],
    ] as $item) {
        $extraction->items()->create(['realm_id' => $realm->id, 'status' => ExtractionItemStatus::Proposed, ...$item]);
    }

    return $extraction;
}

/**
 * The item of the extraction with the key, fresh from the database.
 */
function ambiguousItem(Extraction $extraction, string $key): ExtractionItem
{
    return $extraction->items()->where('key', $key)->firstOrFail();
}

/**
 * The ids of the people that like a genre in the graph.
 *
 * @return list<string>
 */
function triphopFans(): array
{
    return test()->graph()->run('MATCH (p:Person)-[:LIKES]->(:Genre {name: "Trip-hop"}) RETURN p.id AS id ORDER BY id')->map(fn ($row) => $row->get('id'))->toArray();
}

it('stores every candidate of an ambiguous phrase as options and no suggested match', function () {
    $parsed = app(ExtractionParser::class)->parse(sisterLikesJazz($this->eva), ambiguousCandidates($this->sisters, true));
    $sister = collect($parsed->items)->firstWhere('key', 's');

    expect($sister['suggested_match'])->toBeNull()
        ->and($sister['options'])->toBe($this->sisters)
        ->and(collect($parsed->items)->firstWhere('key', 'j')['options'])->toBeNull();
});

it('suggests the one candidate of an unambiguous phrase and keeps only its id, label and name', function () {
    $parsed = app(ExtractionParser::class)->parse(sisterLikesJazz($this->eva), ambiguousCandidates([$this->sisters[0]], false));
    $items = collect($parsed->items)->keyBy('key');

    expect($items['s']['suggested_match'])->toBe($this->sisters[0])
        ->and($items['s']['options'])->toBeNull()
        ->and($items['j']['suggested_match'])->toBe(['id' => 'genre-jazz', 'label' => 'Genre', 'name' => 'jazz']);
});

it('stores the options of an extraction run on the item', function () {
    $bas = app(ManualEntry::class)->addPerson($this->author, $this->realm, 'Bas')->payload['nodes'][0]['id'];
    app(ManualEntry::class)->addFact($this->author, $this->realm, $bas, 'SIBLING_OF', $this->eva);
    app(ManualEntry::class)->addFact($this->author, $this->realm, $this->iris, 'SIBLING_OF', $bas);
    RealmMembership::query()->where('user_id', $this->author->id)->update(['person_node_id' => $bas]);
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id, 'text' => 'my sister likes jazz']);
    $reply = sisterLikesJazz($this->eva);
    $reply['nodes'][1]['id'] = null;
    $this->fakeModels()->replyWith(json_encode($reply));

    $extraction = app(Extractor::class)->extract($note);

    expect(ambiguousItem($extraction, 's')->options)->toEqualCanonicalizing($this->sisters)
        ->and(ambiguousItem($extraction, 's')->suggested_match)->toBeNull();
});

it('refuses to approve or edit a node with options', function () {
    $review = app(ExtractionReview::class);

    expect(fn () => $review->approve($this->author, ambiguousItem($this->extraction, 's')))
        ->toThrow(ReviewDecisionRefused::class, 'Item s is ambiguous; link it to one of its options or reject it.')
        ->and(fn () => $review->edit($this->author, ambiguousItem($this->extraction, 's'), ['properties' => ['name' => 'Eva']]))
        ->toThrow(ReviewDecisionRefused::class, 'Item s is ambiguous')
        ->and(fn () => $review->link($this->author, ambiguousItem($this->extraction, 's')))
        ->toThrow(ReviewDecisionRefused::class)
        ->and(ambiguousItem($this->extraction, 's')->status)->toBe(ExtractionItemStatus::Proposed);
});

it('refuses the edge until the node is linked, then writes it to the chosen option', function () {
    $review = app(ExtractionReview::class);
    $review->approve($this->author, ambiguousItem($this->extraction, 'g'));

    expect(fn () => $review->approve($this->author, ambiguousItem($this->extraction, 's-LIKES->g')))->toThrow(ReviewDecisionRefused::class);

    $review->link($this->author, ambiguousItem($this->extraction, 's'), $this->iris);
    $review->approve($this->author, ambiguousItem($this->extraction, 's-LIKES->g'));

    expect(triphopFans())->toBe([$this->iris])
        ->and(ambiguousItem($this->extraction, 's')->options)->toBe($this->sisters);
});

it('accepts a link to a visible node outside the options', function () {
    $review = app(ExtractionReview::class);

    $review->link($this->author, ambiguousItem($this->extraction, 's'), $this->kim);

    expect(ambiguousItem($this->extraction, 's')->linked_node_id)->toBe($this->kim);
});

it('approves everything else in a bulk approval and leaves the node with options and its edges open', function () {
    $approved = app(ExtractionReview::class)->approveAll($this->author, $this->extraction);

    expect($approved)->toBe(1)
        ->and(ambiguousItem($this->extraction, 'g')->status)->toBe(ExtractionItemStatus::Approved)
        ->and(ambiguousItem($this->extraction, 's')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and(ambiguousItem($this->extraction, 's-LIKES->g')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and($this->extraction->refresh()->status)->toBe(ExtractionStatus::Proposed);
});

it('shows the options as a choice that links the node', function () {
    $item = ambiguousItem($this->extraction, 's');

    $this->actingAs($this->author)->get(route('review.show', $this->extraction))
        ->assertOk()
        ->assertSee(__('Ambiguous: pick who is meant'))
        ->assertSee('name="node_id" value="'.$this->eva.'"', false)
        ->assertSee('name="node_id" value="'.$this->iris.'"', false)
        ->assertSee(route('review.items.link', [$this->extraction, $item]), false)
        ->assertDontSee('action="'.route('review.items.approve', [$this->extraction, $item]).'"', false);

    $this->actingAs($this->author)->post(route('review.items.link', [$this->extraction, $item]), ['node_id' => $this->eva]);

    expect(ambiguousItem($this->extraction, 's')->linked_node_id)->toBe($this->eva);
});

it('gives each ambiguous phrase its own options when a person matches two phrases', function () {
    $entry = app(ManualEntry::class);
    $bas = $entry->addPerson($this->author, $this->realm, 'Bas')->payload['nodes'][0]['id'];
    $jan = $entry->addPerson($this->author, $this->realm, 'Jan')->payload['nodes'][0]['id'];
    $ria = $entry->addPerson($this->author, $this->realm, 'Ria')->payload['nodes'][0]['id'];
    $entry->addFact($this->author, $this->realm, $jan, 'PARENT_OF', $bas);
    $entry->addFact($this->author, $this->realm, $ria, 'PARENT_OF', $bas);
    $entry->addFact($this->author, $this->realm, $bas, 'SIBLING_OF', $this->eva);
    $entry->addFact($this->author, $this->realm, $jan, 'SIBLING_OF', $bas);
    RealmMembership::query()->where('user_id', $this->author->id)->update(['person_node_id' => $bas]);
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id, 'text' => 'my dad and my sister like jazz']);
    $this->fakeModels()->replyWith(json_encode([
        'nodes' => [
            ['key' => 'd', 'id' => $ria, 'label' => 'Person', 'properties' => ['name' => 'Ria']],
            ['key' => 's', 'id' => $this->eva, 'label' => 'Person', 'properties' => ['name' => 'Eva']],
            ['key' => 'j', 'id' => null, 'label' => 'Genre', 'properties' => ['name' => 'jazz']],
        ],
        'edges' => [
            ['from' => 'd', 'type' => 'LIKES', 'to' => 'j', 'valid_from' => null, 'confidence' => 0.8],
            ['from' => 's', 'type' => 'LIKES', 'to' => 'j', 'valid_from' => null, 'confidence' => 0.8],
        ],
        'new_types' => [],
    ]));

    $extraction = app(Extractor::class)->extract($note);

    expect(ambiguousItem($extraction, 's')->options)->toEqualCanonicalizing([
        ['id' => $this->eva, 'label' => 'Person', 'name' => 'Eva'],
        ['id' => $jan, 'label' => 'Person', 'name' => 'Jan'],
    ])->and(ambiguousItem($extraction, 'd')->options)->toEqualCanonicalizing([
        ['id' => $jan, 'label' => 'Person', 'name' => 'Jan'],
        ['id' => $ria, 'label' => 'Person', 'name' => 'Ria'],
    ]);
});
