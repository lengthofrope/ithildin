<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionReview;
use App\Extraction\ExtractionStatus;
use App\Extraction\ReviewDecisionRefused;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use App\Models\Note;
use App\Models\NoteFact;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create(['name' => 'Bas']);
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
});

/**
 * A user with the role in the realm.
 */
function reviewMember(Realm $realm, RealmRole $role): User
{
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    return $user;
}

/**
 * A captured note of the author with a proposed extraction holding the given items.
 *
 * @param list<array<string, mixed>> $items item attributes; kind, key and proposal are required
 */
function reviewExtraction(User $author, Realm $realm, array $items, NoteVisibility $visibility = NoteVisibility::Shared): Extraction
{
    $note = Note::factory()->create([
        'realm_id' => $realm->id,
        'author_id' => $author->id,
        'visibility' => $visibility,
        'origin' => NoteOrigin::Capture,
        'text' => 'I am a big fan of Björk',
    ]);
    $extraction = Extraction::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'status' => ExtractionStatus::Proposed]);

    foreach ($items as $item) {
        $extraction->items()->create([
            'realm_id' => $realm->id,
            'status' => ExtractionItemStatus::Proposed,
            'confidence' => null,
            ...$item,
        ]);
    }

    return $extraction;
}

/**
 * The items of "Bas likes Björk": two new nodes and the edge between them.
 *
 * @return list<array<string, mixed>>
 */
function likesItems(float $confidence = 0.8, ?string $validFrom = null): array
{
    return [
        ['kind' => 'node', 'key' => 'me', 'proposal' => ['label' => 'Person', 'properties' => ['name' => 'Bas']]],
        ['kind' => 'node', 'key' => 'bjork', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'Björk']]],
        ['kind' => 'edge', 'key' => 'me-LIKES->bjork', 'proposal' => ['from' => 'me', 'type' => 'LIKES', 'to' => 'bjork', 'valid_from' => $validFrom], 'confidence' => $confidence],
    ];
}

dataset('reviewers', [
    'the author' => [fn () => test()->author, true],
    'a realm admin' => [fn () => reviewMember(test()->realm, RealmRole::RealmAdmin), true],
    'a global admin' => [fn () => User::factory()->create(['is_global_admin' => true]), true],
    'another contributor' => [fn () => reviewMember(test()->realm, RealmRole::Contributor), false],
    'a reader of all shared notes' => [fn () => reviewMember(test()->realm, RealmRole::ReaderAll), false],
    'a realm admin of another realm' => [fn () => reviewMember(Realm::factory()->create(), RealmRole::RealmAdmin), false],
]);

it('lets the author, realm admins and global admins view and decide, and refuses everyone else', function (Closure $user, bool $allowed) {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    $reviewer = $user();

    expect(Gate::forUser($reviewer)->allows('view', $extraction))->toBe($allowed)
        ->and(Gate::forUser($reviewer)->allows('decide', $extraction))->toBe($allowed);
})->with('reviewers');

it('refuses the author once they may no longer write in the realm', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    app(MembershipManager::class)->changeRole($this->author, $this->realm, RealmRole::ReaderAll);

    expect(Gate::forUser($this->author)->allows('decide', $extraction))->toBeFalse()
        ->and(Gate::forUser($this->author)->allows('view', $extraction))->toBeFalse();
});

/**
 * Run a Cypher query on the test graph, with the test realm's id as `$realm`, and return its rows as arrays; queries stay inside the realm because parallel lanes share the test graph.
 *
 * @param array<string, mixed> $parameters
 * @return list<array<string, mixed>>
 */
function reviewRows(string $cypher, array $parameters = []): array
{
    $rows = [];

    foreach (test()->graph()->run($cypher, [...$parameters, 'realm' => test()->realm->id]) as $row) {
        $rows[] = $row->toArray();
    }

    return $rows;
}

/**
 * The item of the extraction with the key.
 */
function reviewItem(Extraction $extraction, string $key): ExtractionItem
{
    return $extraction->items()->where('key', $key)->sole();
}

/**
 * Approve the items with the keys, in order, as the user.
 */
function approveKeys(User $user, Extraction $extraction, string ...$keys): void
{
    foreach ($keys as $key) {
        app(ExtractionReview::class)->approve($user, reviewItem($extraction, $key));
    }
}

it('writes an approved edge with the note as source, user origin, approved status, its confidence and the note time and visibility', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems(0.8), NoteVisibility::Private);
    $note = $extraction->note;

    approveKeys($this->author, $extraction, 'me', 'bjork', 'me-LIKES->bjork');

    $rows = reviewRows('MATCH (p:Person {realm_id: $realm})-[r:LIKES]->(a:Artist {realm_id: $realm}) RETURN p.name AS person, a.name AS artist, properties(r) AS r, toString(r.valid_from) AS valid_from');
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['person'])->toBe('Bas')
        ->and($rows[0]['artist'])->toBe('Björk');

    $edge = $rows[0]['r']->toArray();
    expect($edge['source_note_id'])->toBe($note->id)
        ->and($edge['origin'])->toBe('user')
        ->and($edge['status'])->toBe('approved')
        ->and($edge['confidence'])->toBe(0.8)
        ->and($edge['visibility'])->toBe('private')
        ->and($edge['author_id'])->toBe($this->author->id)
        ->and($edge['realm_id'])->toBe($this->realm->id)
        ->and(CarbonImmutable::parse($rows[0]['valid_from'])->getTimestamp())->toBe($note->created_at->getTimestamp());

    $item = reviewItem($extraction, 'me-LIKES->bjork');
    expect($item->status)->toBe(ExtractionItemStatus::Approved)
        ->and($item->decided_by)->toBe($this->author->id)
        ->and($item->decided_at)->not->toBeNull();

    $facts = NoteFact::query()->where('note_id', $note->id)->orderBy('id')->get();
    expect($facts)->toHaveCount(3)
        ->and($facts[2]->payload['edges'][0])->toMatchArray(['type' => 'LIKES', 'confidence' => 0.8])
        ->and(CarbonImmutable::parse($facts[2]->payload['edges'][0]['valid_from'])->getTimestamp())->toBe($note->created_at->getTimestamp());
});

it('starts an approved edge at its proposed valid_from', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems(0.6, '2019-06'));

    approveKeys($this->author, $extraction, 'me', 'bjork', 'me-LIKES->bjork');

    $rows = reviewRows('MATCH ({realm_id: $realm})-[r:LIKES]->() RETURN toString(r.valid_from) AS valid_from');
    expect(CarbonImmutable::parse($rows[0]['valid_from'])->toDateString())->toBe('2019-06-01');
});

it('writes an approved node mentioned in the note without any other edge', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());

    approveKeys($this->author, $extraction, 'me');

    $rows = reviewRows('MATCH (p:Person {realm_id: $realm})-[m:MENTIONED_IN]->(n) RETURN p.name AS name, p.realm_id AS realm, n.id AS note');
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['name' => 'Bas', 'realm' => $this->realm->id, 'note' => $extraction->note_id])
        ->and(reviewRows('MATCH (:Person {realm_id: $realm})-[r]->() WHERE type(r) <> "MENTIONED_IN" RETURN r'))->toBe([]);
});

it('leaves the graph unchanged until an item is approved and never writes a rejected item', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());

    expect(reviewRows('MATCH (n {realm_id: $realm}) RETURN n'))->toBe([]);

    foreach (['me-LIKES->bjork', 'bjork', 'me'] as $key) {
        app(ExtractionReview::class)->reject($this->author, reviewItem($extraction, $key));
    }

    expect(reviewRows('MATCH (n {realm_id: $realm}) RETURN n'))->toBe([])
        ->and(NoteFact::count())->toBe(0)
        ->and($extraction->items()->pluck('status')->unique()->all())->toBe([ExtractionItemStatus::Rejected])
        ->and(reviewItem($extraction, 'me')->decided_by)->toBe($this->author->id);
});

it('refuses decisions of a user who may not review the note and writes nothing', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    $other = reviewMember($this->realm, RealmRole::Contributor);

    expect(fn () => app(ExtractionReview::class)->approve($other, reviewItem($extraction, 'me')))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ExtractionReview::class)->reject($other, reviewItem($extraction, 'me')))->toThrow(AuthorizationException::class)
        ->and(reviewItem($extraction, 'me')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and(reviewRows('MATCH (n {realm_id: $realm}) RETURN n'))->toBe([]);
});

it('writes the edited relation type and valid_from of an edge and keeps the proposal untouched', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems(0.7));
    approveKeys($this->author, $extraction, 'me', 'bjork');
    $edge = reviewItem($extraction, 'me-LIKES->bjork');

    app(ExtractionReview::class)->edit($this->author, $edge, ['type' => 'LISTENED_TO', 'valid_from' => '2001']);

    $rows = reviewRows('MATCH (:Person {realm_id: $realm})-[r]->(:Artist) WHERE type(r) <> "MENTIONED_IN" RETURN type(r) AS type, toString(r.valid_from) AS valid_from');
    $edge->refresh();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['type'])->toBe('LISTENS_TO')
        ->and(CarbonImmutable::parse($rows[0]['valid_from'])->toDateString())->toBe('2001-01-01')
        ->and($edge->status)->toBe(ExtractionItemStatus::Approved)
        ->and($edge->proposal)->toBe(['from' => 'me', 'type' => 'LIKES', 'to' => 'bjork', 'valid_from' => null])
        ->and($edge->edited)->toBe(['from' => 'me', 'type' => 'LISTENS_TO', 'to' => 'bjork', 'valid_from' => '2001']);
});

it('writes the edited label and properties of a node and keeps the proposal untouched', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    $node = reviewItem($extraction, 'bjork');

    app(ExtractionReview::class)->edit($this->author, $node, ['label' => 'Person', 'properties' => ['name' => 'Björk Guðmundsdóttir', 'birth_year' => 1965]]);

    $rows = reviewRows('MATCH (p:Person {realm_id: $realm}) RETURN p.name AS name, p.birth_year AS year, p.id AS id');
    $node->refresh();
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['name' => 'Björk Guðmundsdóttir', 'year' => 1965, 'id' => app(ExtractionReview::class)->nodeId($node)])
        ->and(reviewRows('MATCH (a:Artist {realm_id: $realm}) RETURN a'))->toBe([])
        ->and($node->proposal)->toBe(['label' => 'Artist', 'properties' => ['name' => 'Björk']])
        ->and($node->edited)->toBe(['label' => 'Person', 'properties' => ['name' => 'Björk Guðmundsdóttir', 'birth_year' => 1965]]);
});

dataset('refused edits', [
    'an unknown relationship type' => ['me-LIKES->bjork', ['type' => 'WORSHIPS']],
    'a type extraction may not propose' => ['me-LIKES->bjork', ['type' => 'SAME_AS']],
    'a type the endpoints do not allow' => ['me-LIKES->bjork', ['type' => 'PARENT_OF']],
    'a malformed valid_from' => ['me-LIKES->bjork', ['valid_from' => 'last summer']],
    'a valid_from that is not a calendar day' => ['me-LIKES->bjork', ['valid_from' => '2019-02-30']],
    'a valid_from with month 13' => ['me-LIKES->bjork', ['valid_from' => '2019-13']],
    'a node field on an edge' => ['me-LIKES->bjork', ['label' => 'Person']],
    'an unknown label' => ['bjork', ['label' => 'Band']],
    'the Note label' => ['bjork', ['label' => 'Note']],
    'a property the label does not allow' => ['bjork', ['properties' => ['name' => 'Björk', 'country' => 'Iceland']]],
    'a missing naming property' => ['bjork', ['properties' => ['aliases' => ['Bjork']]]],
    'an edge field on a node' => ['bjork', ['type' => 'LIKES']],
]);

it('refuses an edit outside the ontology and leaves the item proposed', function (string $key, array $changes) {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());

    if (str_contains($key, '->')) {
        approveKeys($this->author, $extraction, 'me', 'bjork');
    }

    expect(fn () => app(ExtractionReview::class)->edit($this->author, reviewItem($extraction, $key), $changes))->toThrow(ReviewDecisionRefused::class);

    $item = reviewItem($extraction, $key);
    expect($item->status)->toBe(ExtractionItemStatus::Proposed)
        ->and($item->edited)->toBeNull()
        ->and(reviewRows('MATCH ({realm_id: $realm})-[r]->() WHERE type(r) <> "MENTIONED_IN" RETURN r'))->toBe([]);
})->with('refused edits');

it('refuses an edge whose endpoint was edited to a label the relationship type does not allow', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    approveKeys($this->author, $extraction, 'me');
    app(ExtractionReview::class)->edit($this->author, reviewItem($extraction, 'bjork'), ['label' => 'Person']);

    expect(fn () => approveKeys($this->author, $extraction, 'me-LIKES->bjork'))->toThrow(ReviewDecisionRefused::class);

    expect(reviewItem($extraction, 'me-LIKES->bjork')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and(reviewRows('MATCH ({realm_id: $realm})-[r:LIKES]->() RETURN r'))->toBe([]);
});

it('refuses to approve a node whose label is not in the ontology and writes nothing', function () {
    $extraction = reviewExtraction($this->author, $this->realm, [
        ['kind' => 'node', 'key' => 'band', 'proposal' => ['label' => 'Band', 'properties' => ['name' => 'Sugarcubes']]],
    ]);

    expect(fn () => approveKeys($this->author, $extraction, 'band'))->toThrow(ReviewDecisionRefused::class);

    expect(reviewItem($extraction, 'band')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and(reviewRows('MATCH (n:Band {realm_id: $realm}) RETURN n'))->toBe([]);
});

it('refuses approve all when an edge no longer fits the ontology', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    approveKeys($this->author, $extraction, 'me');
    app(ExtractionReview::class)->edit($this->author, reviewItem($extraction, 'bjork'), ['label' => 'Person']);

    expect(fn () => app(ExtractionReview::class)->approveAll($this->author, $extraction))->toThrow(ReviewDecisionRefused::class);

    expect(reviewItem($extraction, 'me-LIKES->bjork')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and(reviewRows('MATCH ({realm_id: $realm})-[r:LIKES]->() RETURN r'))->toBe([]);
});

/**
 * An Artist "Björk" with an alias already in the realm's graph, written from an earlier note of the author; returns its id, unique because parallel lanes share the test graph.
 */
function existingBjork(User $author, Realm $realm): string
{
    $id = 'artist-bjork-'.Str::uuid();
    $earlier = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id]);
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $realm->id,
        provenance: new Provenance(authorId: $author->id, visibility: NoteVisibility::Shared, sourceNoteId: $earlier->id),
        nodes: [new NodeWrite('Artist', $id, ['name' => 'Björk', 'aliases' => ['Bjork']])],
    ));

    return $id;
}

/**
 * The "Bas likes Björk" items with Björk suggested as the existing artist.
 *
 * @return list<array<string, mixed>>
 */
function linkableItems(string $id): array
{
    $items = likesItems();
    $items[1]['suggested_match'] = ['id' => $id, 'label' => 'Artist', 'name' => 'Björk'];

    return $items;
}

it('links a node to its suggested existing node, points its edges there and creates no node', function () {
    $bjorkId = existingBjork($this->author, $this->realm);
    $extraction = reviewExtraction($this->author, $this->realm, linkableItems($bjorkId));

    app(ExtractionReview::class)->link($this->author, reviewItem($extraction, 'bjork'));
    approveKeys($this->author, $extraction, 'me', 'me-LIKES->bjork');

    $bjork = reviewItem($extraction, 'bjork');
    expect($bjork->status)->toBe(ExtractionItemStatus::Approved)
        ->and($bjork->linked_node_id)->toBe($bjorkId)
        ->and(reviewRows('MATCH (a:Artist {realm_id: $realm}) RETURN a.id AS id, a.aliases AS aliases'))->toHaveCount(1)
        ->and(reviewRows('MATCH (:Person {realm_id: $realm})-[:LIKES]->(a:Artist {realm_id: $realm}) RETURN a.id AS id'))->toBe([['id' => $bjorkId]])
        ->and(reviewRows('MATCH (a:Artist {realm_id: $realm})-[:MENTIONED_IN]->(n {id: $note}) RETURN a.id AS id', ['note' => $extraction->note_id]))->toBe([['id' => $bjorkId]]);

    $aliases = reviewRows('MATCH (a:Artist {realm_id: $realm}) RETURN a.aliases AS aliases')[0]['aliases']->toArray();
    expect($aliases)->toBe(['Bjork']);

    $fact = NoteFact::query()->where('note_id', $extraction->note_id)->orderBy('id')->first();
    expect($fact->payload['nodes'][0])->toBe(['label' => 'Artist', 'id' => $bjorkId, 'properties' => ['name' => 'Björk'], 'create_only' => true]);
});

it('refuses to link a node without a suggested match or an edge', function (string $key) {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());

    expect(fn () => app(ExtractionReview::class)->link($this->author, reviewItem($extraction, $key)))->toThrow(ReviewDecisionRefused::class)
        ->and(reviewItem($extraction, $key)->status)->toBe(ExtractionItemStatus::Proposed)
        ->and(reviewRows('MATCH (n {realm_id: $realm}) RETURN n'))->toBe([]);
})->with(['bjork', 'me-LIKES->bjork']);

it('refuses an edge while an endpoint is still proposed', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    approveKeys($this->author, $extraction, 'me');

    expect(fn () => approveKeys($this->author, $extraction, 'me-LIKES->bjork'))->toThrow(ReviewDecisionRefused::class, 'Approve or link node bjork before its edges.')
        ->and(reviewItem($extraction, 'me-LIKES->bjork')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and(reviewRows('MATCH ({realm_id: $realm})-[r:LIKES]->() RETURN r'))->toBe([]);
});

it('rejects the open edges of a rejected node, as they can never be approved', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());

    app(ExtractionReview::class)->reject($this->author, reviewItem($extraction, 'bjork'));

    expect(reviewItem($extraction, 'me-LIKES->bjork')->status)->toBe(ExtractionItemStatus::Rejected)
        ->and(reviewItem($extraction, 'me-LIKES->bjork')->decided_by)->toBe($this->author->id)
        ->and(reviewItem($extraction, 'me')->status)->toBe(ExtractionItemStatus::Proposed);
});

it('approves all open items of a note, nodes before edges, and skips items waiting for a new type', function () {
    $extraction = reviewExtraction($this->author, $this->realm, [
        likesItems()[2],
        ['kind' => 'node', 'key' => 'band', 'proposal' => ['label' => 'Band', 'properties' => ['name' => 'Sugarcubes']], 'status' => ExtractionItemStatus::WaitingType],
        likesItems()[0],
        likesItems()[1],
    ]);

    $approved = app(ExtractionReview::class)->approveAll($this->author, $extraction);

    expect($approved)->toBe(3)
        ->and(reviewItem($extraction, 'band')->status)->toBe(ExtractionItemStatus::WaitingType)
        ->and($extraction->items()->where('status', ExtractionItemStatus::Approved->value)->count())->toBe(3)
        ->and(reviewRows('MATCH (p:Person {realm_id: $realm})-[r:LIKES]->(a:Artist {realm_id: $realm}) RETURN p.name AS p, a.name AS a'))->toBe([['p' => 'Bas', 'a' => 'Björk']]);
});

it('refuses approve all to a user who may not review the note', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());

    expect(fn () => app(ExtractionReview::class)->approveAll(reviewMember($this->realm, RealmRole::Contributor), $extraction))->toThrow(AuthorizationException::class)
        ->and(reviewRows('MATCH (n {realm_id: $realm}) RETURN n'))->toBe([]);
});

it('gives the second of two concurrent decisions on an item a stale error and writes once', function (string $second) {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    $admin = reviewMember($this->realm, RealmRole::RealmAdmin);
    $first = reviewItem($extraction, 'me');
    $stale = reviewItem($extraction, 'me');

    app(ExtractionReview::class)->approve($this->author, $first);

    expect(fn () => app(ExtractionReview::class)->{$second}($admin, $stale))->toThrow(ReviewDecisionRefused::class, 'Item me was already decided.')
        ->and(reviewItem($extraction, 'me')->decided_by)->toBe($this->author->id)
        ->and(reviewRows('MATCH (p:Person {realm_id: $realm}) RETURN p'))->toHaveCount(1)
        ->and(NoteFact::count())->toBe(1);
})->with(['approve', 'reject']);

it('flags an approved new node whose normalised name equals an existing node of the same label in the realm', function () {
    existingBjork($this->author, $this->realm);
    $items = likesItems();
    $items[1]['proposal']['properties']['name'] = '  BJORK ';
    $extraction = reviewExtraction($this->author, $this->realm, $items);

    approveKeys($this->author, $extraction, 'me', 'bjork');

    expect(reviewItem($extraction, 'bjork')->duplicate_of_existing)->toBeTrue()
        ->and(reviewItem($extraction, 'me')->duplicate_of_existing)->toBeFalse();
});

it('does not flag a linked node, a node of another label or a name that only exists in another realm', function () {
    $bjorkId = existingBjork($this->author, $this->realm);
    $otherRealm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->author, $otherRealm, RealmRole::Contributor);
    existingBjork($this->author, $otherRealm);

    $linked = reviewExtraction($this->author, $this->realm, linkableItems($bjorkId));
    app(ExtractionReview::class)->link($this->author, reviewItem($linked, 'bjork'));

    $person = reviewExtraction($this->author, $this->realm, [['kind' => 'node', 'key' => 'p', 'proposal' => ['label' => 'Person', 'properties' => ['name' => 'Björk']]]]);
    approveKeys($this->author, $person, 'p');

    $elsewhere = reviewExtraction($this->author, Realm::factory()->create(), likesItems());
    app(MembershipManager::class)->add($this->author, $elsewhere->realm, RealmRole::Contributor);
    approveKeys($this->author, $elsewhere, 'bjork');

    expect(reviewItem($linked, 'bjork')->duplicate_of_existing)->toBeFalse()
        ->and(reviewItem($person, 'p')->duplicate_of_existing)->toBeFalse()
        ->and(reviewItem($elsewhere, 'bjork')->duplicate_of_existing)->toBeFalse();
});

it('keeps the extraction open while an item waits for a new type', function () {
    $extraction = reviewExtraction($this->author, $this->realm, [
        ...likesItems(),
        ['kind' => 'node', 'key' => 'band', 'proposal' => ['label' => 'Band', 'properties' => ['name' => 'Sugarcubes']], 'status' => ExtractionItemStatus::WaitingType],
    ]);

    app(ExtractionReview::class)->approveAll($this->author, $extraction);

    expect($extraction->refresh()->status)->toBe(ExtractionStatus::Proposed)
        ->and(fn () => app(ExtractionReview::class)->reject($this->author, reviewItem($extraction, 'band')))->toThrow(ReviewDecisionRefused::class);
});

it('marks the extraction reviewed once every item is decided', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());

    approveKeys($this->author, $extraction, 'me', 'bjork');
    expect($extraction->refresh()->status)->toBe(ExtractionStatus::Proposed);

    app(ExtractionReview::class)->reject($this->author, reviewItem($extraction, 'me-LIKES->bjork'));
    expect($extraction->refresh()->status)->toBe(ExtractionStatus::Reviewed);
});

it('marks the extraction reviewed when rejecting a node closes its last open edge', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    approveKeys($this->author, $extraction, 'me');

    app(ExtractionReview::class)->reject($this->author, reviewItem($extraction, 'bjork'));

    expect($extraction->refresh()->status)->toBe(ExtractionStatus::Reviewed);
});

it('refuses decisions on an extraction that is no longer proposed, such as one superseded by a withdrawal', function (string $action) {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    $extraction->update(['status' => ExtractionStatus::Superseded]);
    $review = app(ExtractionReview::class);

    $decide = match ($action) {
        'approve' => fn () => $review->approve($this->author, reviewItem($extraction, 'me')),
        'edit' => fn () => $review->edit($this->author, reviewItem($extraction, 'me'), ['properties' => ['name' => 'Bas K']]),
        'reject' => fn () => $review->reject($this->author, reviewItem($extraction, 'me')),
        'approve all' => fn () => $review->approveAll($this->author, $extraction),
    };

    expect($decide)->toThrow(ReviewDecisionRefused::class, 'This extraction is no longer open for review.')
        ->and(reviewItem($extraction, 'me')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and($extraction->refresh()->status)->toBe(ExtractionStatus::Superseded)
        ->and(reviewRows('MATCH (n {realm_id: $realm}) RETURN n'))->toBe([]);
})->with(['approve', 'edit', 'reject', 'approve all']);
