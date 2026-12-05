<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionReview;
use App\Extraction\ExtractionStatus;
use App\Extraction\ReviewDecisionRefused;
use App\Graph\GraphAmendmentKind;
use App\Graph\GraphRebuilder;
use App\Graph\GraphWriteRefused;
use App\Graph\UnknownOntologyType;
use App\Graph\ManualEntry;
use App\Graph\NodeMerge;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use App\Models\GraphAmendment;
use App\Models\NodeRedirect;
use App\Models\Note;
use App\Models\NoteFact;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->admin = User::factory()->create();
    $this->author = User::factory()->create();
    app(MembershipManager::class)->add($this->admin, $this->realm, RealmRole::RealmAdmin);
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
    $this->jan = app(ManualEntry::class)->addPerson($this->author, $this->realm, 'Jan', ['dad'])->payload['nodes'][0]['id'];
    $this->extraction = linkExtraction($this->author, $this->realm, 'Jantje');
});

/**
 * A proposed extraction of the author's note "<name> likes trip-hop": a person without a suggested match, a genre and the edge.
 */
function linkExtraction(User $author, Realm $realm, string $name): Extraction
{
    $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id, 'origin' => NoteOrigin::Capture, 'text' => "{$name} likes trip-hop"]);
    $extraction = Extraction::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'status' => ExtractionStatus::Proposed]);

    foreach ([
        ['kind' => 'node', 'key' => 'p', 'proposal' => ['label' => 'Person', 'properties' => ['name' => $name]]],
        ['kind' => 'node', 'key' => 'g', 'proposal' => ['label' => 'Genre', 'properties' => ['name' => 'Trip-hop']]],
        ['kind' => 'edge', 'key' => 'p-LIKES->g', 'proposal' => ['from' => 'p', 'type' => 'LIKES', 'to' => 'g', 'valid_from' => null], 'confidence' => 0.8],
    ] as $item) {
        $extraction->items()->create(['realm_id' => $realm->id, 'status' => ExtractionItemStatus::Proposed, ...$item]);
    }

    return $extraction;
}

/**
 * The item of the extraction with the key, fresh from the database.
 */
function linkItem(Extraction $extraction, string $key): ExtractionItem
{
    return $extraction->items()->where('key', $key)->firstOrFail();
}

/**
 * The aliases of the node with the id.
 *
 * @return list<string>
 */
function linkedAliases(string $nodeId): array
{
    return test()->graph()->run('MATCH (n {id: $id}) RETURN n.aliases AS a', ['id' => $nodeId])->first()->get('a')?->toArray() ?? [];
}

it('links a proposal without a suggestion to a chosen visible node and adds the proposed name as alias', function () {
    $review = app(ExtractionReview::class);

    $review->link($this->author, linkItem($this->extraction, 'p'), $this->jan);
    $review->approve($this->author, linkItem($this->extraction, 'g'));
    $review->approve($this->author, linkItem($this->extraction, 'p-LIKES->g'));

    $amendment = GraphAmendment::query()->sole();

    expect(linkItem($this->extraction, 'p')->status)->toBe(ExtractionItemStatus::Approved)
        ->and(linkItem($this->extraction, 'p')->linked_node_id)->toBe($this->jan)
        ->and($this->graph()->run('MATCH (p:Person {realm_id: $r}) RETURN count(p) AS c', ['r' => $this->realm->id])->first()->get('c'))->toBe(1)
        ->and($this->graph()->run('MATCH (p:Person)-[:LIKES]->(:Genre) RETURN p.id AS id')->first()->get('id'))->toBe($this->jan)
        ->and(linkedAliases($this->jan))->toBe(['dad', 'Jantje'])
        ->and($amendment->kind)->toBe(GraphAmendmentKind::Alias)
        ->and($amendment->node_ids)->toBe([$this->jan])
        ->and($amendment->actor_id)->toBe($this->author->id);
});

it('links to another node than the suggested one', function () {
    $piet = app(ManualEntry::class)->addPerson($this->author, $this->realm, 'Piet')->payload['nodes'][0]['id'];
    linkItem($this->extraction, 'p')->update(['suggested_match' => ['id' => $piet, 'label' => 'Person', 'name' => 'Piet']]);

    app(ExtractionReview::class)->link($this->author, linkItem($this->extraction, 'p'), $this->jan);

    expect(linkItem($this->extraction, 'p')->linked_node_id)->toBe($this->jan)
        ->and(NoteFact::query()->where('note_id', $this->extraction->note_id)->sole()->payload['nodes'][0])
        ->toBe(['label' => 'Person', 'id' => $this->jan, 'properties' => ['name' => 'Jan'], 'create_only' => true]);
});

it('records no alias when the proposed name is already the name or an alias of the node', function (string $name) {
    $extraction = linkExtraction($this->author, $this->realm, $name);

    app(ExtractionReview::class)->link($this->author, linkItem($extraction, 'p'), $this->jan);

    expect(GraphAmendment::query()->count())->toBe(0)
        ->and(linkedAliases($this->jan))->toBe(['dad']);
})->with(['the name' => ' jan', 'an alias' => 'Dad']);

it('refuses a node of another label and leaves the item proposed', function () {
    $genre = app(ManualEntry::class)->addFact($this->author, $this->realm, $this->jan, 'LIKES', ['label' => 'Genre', 'name' => 'Jazz'])->payload['nodes'][0]['id'];

    expect(fn () => app(ExtractionReview::class)->link($this->author, linkItem($this->extraction, 'p'), $genre))->toThrow(ReviewDecisionRefused::class);

    expect(linkItem($this->extraction, 'p')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and(GraphAmendment::query()->count())->toBe(0);
});

it('refuses a node of another realm, an unknown node and a merged-away node', function () {
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($this->author, $other, RealmRole::Contributor);
    $foreign = app(ManualEntry::class)->addPerson($this->author, $other, 'Jantje')->payload['nodes'][0]['id'];
    $merged = app(ManualEntry::class)->addPerson($this->author, $this->realm, 'Jan Jansen')->payload['nodes'][0]['id'];
    app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $merged);
    $review = app(ExtractionReview::class);

    foreach ([$foreign, 'no-such-node', $merged] as $nodeId) {
        expect(fn () => $review->link($this->author, linkItem($this->extraction, 'p'), $nodeId))->toThrow(ReviewDecisionRefused::class);
    }

    expect(linkItem($this->extraction, 'p')->status)->toBe(ExtractionItemStatus::Proposed);
});

it('refuses a node the reviewer cannot see', function () {
    $hidden = app(ManualEntry::class)->addPerson($this->admin, $this->realm, 'Geheim', [], null, NoteVisibility::Private)->payload['nodes'][0]['id'];

    expect(fn () => app(ExtractionReview::class)->link($this->author, linkItem($this->extraction, 'p'), $hidden))->toThrow(ReviewDecisionRefused::class);

    expect(linkItem($this->extraction, 'p')->status)->toBe(ExtractionItemStatus::Proposed);
});

it('keeps the link and the alias after a rebuild', function () {
    app(ExtractionReview::class)->link($this->author, linkItem($this->extraction, 'p'), $this->jan);

    app(GraphRebuilder::class)->rebuild($this->realm);

    expect(linkedAliases($this->jan))->toBe(['dad', 'Jantje'])
        ->and($this->graph()->run('MATCH (p:Person {realm_id: $r}) RETURN collect(p.name) AS n', ['r' => $this->realm->id])->first()->get('n')->toArray())->toBe(['Jan']);
});

it('links to the node picked on the review screen', function () {
    $this->actingAs($this->author)
        ->post(route('review.items.link', [$this->extraction, linkItem($this->extraction, 'p')]), ['node_id' => $this->jan])
        ->assertRedirect(route('review.show', $this->extraction));

    expect(linkItem($this->extraction, 'p')->linked_node_id)->toBe($this->jan);
});

it('shows a refused pick next to the item', function () {
    $this->actingAs($this->author)->followingRedirects()
        ->post(route('review.items.link', [$this->extraction, linkItem($this->extraction, 'p')]), ['node_id' => 'no-such-node'])
        ->assertOk()
        ->assertSee('is not a node you can see in this realm');

    expect(linkItem($this->extraction, 'p')->status)->toBe(ExtractionItemStatus::Proposed);
});

it('refuses an empty pick instead of linking to the suggested match', function () {
    $piet = app(ManualEntry::class)->addPerson($this->author, $this->realm, 'Piet')->payload['nodes'][0]['id'];
    linkItem($this->extraction, 'p')->update(['suggested_match' => ['id' => $piet, 'label' => 'Person', 'name' => 'Piet']]);

    $this->actingAs($this->author)->followingRedirects()
        ->post(route('review.items.link', [$this->extraction, linkItem($this->extraction, 'p')]), ['node_id' => ''])
        ->assertOk()
        ->assertSee('Pick a node to link to.');

    expect(linkItem($this->extraction, 'p')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and(linkItem($this->extraction, 'p')->linked_node_id)->toBeNull();
});

it('offers a node picker of the item label to link to another node', function () {
    $item = linkItem($this->extraction, 'p');

    $this->actingAs($this->author)->get(route('review.show', $this->extraction))
        ->assertOk()
        ->assertSee('Link to another node')
        ->assertSee('data-node-picker data-url="'.route('graph.nodes').'" data-label="Person"', false)
        ->assertSee('name="node_id"', false)
        ->assertSee(route('review.items.link', [$this->extraction, $item]), false);
});

it('leaves no node or mention behind when the alias of a link is refused', function () {
    config(['ontology.labels.Person.properties' => ['name', 'birth_year']]);

    expect(fn () => app(ExtractionReview::class)->link($this->author, linkItem($this->extraction, 'p'), $this->jan))->toThrow(UnknownOntologyType::class);

    expect(linkItem($this->extraction, 'p')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and(GraphAmendment::query()->count())->toBe(0)
        ->and(NoteFact::query()->where('note_id', $this->extraction->note_id)->count())->toBe(0)
        ->and($this->graph()->run('MATCH (:Person {realm_id: $r}) RETURN count(*) AS c', ['r' => $this->realm->id])->first()->get('c'))->toBe(1)
        ->and($this->graph()->run('MATCH ()-[m:MENTIONED_IN {source_note_id: $note}]->() RETURN count(m) AS c', ['note' => $this->extraction->note_id])->first()->get('c'))->toBe(0);
});

it('refuses the alias of a link when the node is merged after its redirects were read', function () {
    $johannes = app(ManualEntry::class)->addPerson($this->author, $this->realm, 'Johannes')->payload['nodes'][0]['id'];
    $merge = GraphAmendment::create(['realm_id' => $this->realm->id, 'kind' => GraphAmendmentKind::Alias, 'node_ids' => [$johannes, $this->jan], 'payload' => ['names' => ['Jan']], 'actor_id' => $this->admin->id]);
    $seeded = false;
    DB::listen(function (QueryExecuted $query) use (&$seeded, $johannes, $merge): void {
        if (! $seeded && str_contains($query->sql, 'from "node_redirects"')) {
            $seeded = true;
            NodeRedirect::create(['realm_id' => $this->realm->id, 'from_id' => $this->jan, 'to_id' => $johannes, 'amendment_id' => $merge->id]);
        }
    });

    expect(fn () => app(ExtractionReview::class)->link($this->author, linkItem($this->extraction, 'p'), $this->jan))
        ->toThrow(GraphWriteRefused::class, 'The node was merged meanwhile; try again.');

    expect($seeded)->toBeTrue()
        ->and(linkItem($this->extraction, 'p')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and(GraphAmendment::query()->pluck('id')->all())->toBe([$merge->id])
        ->and(NoteFact::query()->where('note_id', $this->extraction->note_id)->count())->toBe(0)
        ->and(linkedAliases($this->jan))->toBe(['dad']);
});
