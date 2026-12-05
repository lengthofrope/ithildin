<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionReview;
use App\Extraction\ExtractionStatus;
use App\Graph\GraphRebuilder;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\ManualEntry;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Extraction;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->author = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
});

/**
 * A captured note of the author with a proposed extraction holding the items.
 *
 * @param list<array<string, mixed>> $items
 */
function rebuildExtraction(User $author, Realm $realm, array $items, NoteVisibility $visibility = NoteVisibility::Shared): Extraction
{
    $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id, 'visibility' => $visibility, 'origin' => NoteOrigin::Capture]);
    $extraction = Extraction::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'status' => ExtractionStatus::Proposed]);

    foreach ($items as $item) {
        $extraction->items()->create(['realm_id' => $realm->id, 'status' => ExtractionItemStatus::Proposed, 'confidence' => null, ...$item]);
    }

    return $extraction;
}

/**
 * The realm's nodes (id, labels, properties) and edges (type, endpoints, provenance), sorted; valid_from is compared only on edges other than MENTIONED_IN from the given note, as manual facts are written at "now" but replayed at their note's time.
 *
 * @return array{nodes: list<string>, edges: list<string>}
 */
function extractionRebuildSnapshot(int $realmId, string $timedNoteId): array
{
    $nodes = [];
    $edges = [];

    foreach (test()->graph()->run('MATCH (n {realm_id: $r}) RETURN n.id AS id, labels(n) AS labels, properties(n) AS props', ['r' => $realmId]) as $row) {
        $props = $row->get('props')->toArray();
        ksort($props);
        $nodes[] = $row->get('id').'|'.implode(',', $row->get('labels')->toArray()).'|'.json_encode($props);
    }

    foreach (test()->graph()->run('MATCH (a)-[r {realm_id: $r}]->(b) RETURN type(r) AS type, a.id AS a, b.id AS b, properties(r) AS props, toString(r.valid_from) AS valid_from', ['r' => $realmId]) as $row) {
        $props = $row->get('props')->toArray();
        $props['valid_from'] = $row->get('type') !== 'MENTIONED_IN' && $props['source_note_id'] === $timedNoteId ? $row->get('valid_from') : null;
        ksort($props);
        $edges[] = $row->get('type').'|'.$row->get('a').'|'.$row->get('b').'|'.json_encode($props);
    }

    sort($nodes);
    sort($edges);

    return ['nodes' => $nodes, 'edges' => $edges];
}

it('leaves the same graph after ithildin:rebuild-graph, with each extracted edge keeping its confidence and valid_from', function () {
    app(ManualEntry::class)->addFact($this->author, $this->realm, ['label' => 'Person', 'name' => 'Cas'], 'LIKES', ['label' => 'Artist', 'name' => 'Björk']);
    $bjorkId = test()->graph()->run('MATCH (a:Artist {realm_id: $r}) RETURN a.id AS id', ['r' => $this->realm->id])->first()->get('id');

    $extraction = rebuildExtraction($this->author, $this->realm, [
        ['kind' => 'node', 'key' => 'me', 'proposal' => ['label' => 'Person', 'properties' => ['name' => 'Bas']]],
        ['kind' => 'node', 'key' => 'bjork', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'Björk']], 'suggested_match' => ['id' => $bjorkId, 'label' => 'Artist', 'name' => 'Björk']],
        ['kind' => 'node', 'key' => 'homogenic', 'proposal' => ['label' => 'Work', 'properties' => ['title' => 'Homogenic']]],
        ['kind' => 'edge', 'key' => 'me-LIKES->bjork', 'proposal' => ['from' => 'me', 'type' => 'LIKES', 'to' => 'bjork', 'valid_from' => '1997'], 'confidence' => 0.9],
        ['kind' => 'edge', 'key' => 'me-OWNS->homogenic', 'proposal' => ['from' => 'me', 'type' => 'OWNS', 'to' => 'homogenic', 'valid_from' => null], 'confidence' => 0.55],
        ['kind' => 'edge', 'key' => 'bjork-MADE->homogenic', 'proposal' => ['from' => 'bjork', 'type' => 'MADE', 'to' => 'homogenic', 'valid_from' => null], 'confidence' => 0.7],
    ], NoteVisibility::Private);

    $review = app(ExtractionReview::class);
    $review->link($this->author, $extraction->items()->where('key', 'bjork')->sole());
    $review->approve($this->author, $extraction->items()->where('key', 'homogenic')->sole());
    $review->edit($this->author, $extraction->items()->where('key', 'bjork-MADE->homogenic')->sole(), ['valid_from' => '1997-09-22']);
    $review->approveAll($this->author, $extraction);

    $before = extractionRebuildSnapshot($this->realm->id, $extraction->note_id);
    expect(collect($before['edges'])->filter(fn (string $edge) => str_contains($edge, '"confidence":0.55'))->count())->toBe(1)
        ->and(collect($before['edges'])->filter(fn (string $edge) => str_contains($edge, '1997-09-22'))->count())->toBe(1);

    $this->artisan('ithildin:rebuild-graph', ['realm' => $this->realm->id])->assertSuccessful();

    expect(extractionRebuildSnapshot($this->realm->id, $extraction->note_id))->toBe($before);
});

it('recreates a linked node from its match when no other source holds it', function () {
    $bjorkId = 'artist-bjork-'.Str::uuid();
    $other = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id]);
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: $this->author->id, visibility: NoteVisibility::Shared, sourceNoteId: $other->id),
        nodes: [new NodeWrite('Artist', $bjorkId, ['name' => 'Björk'])],
    ));
    $extraction = rebuildExtraction($this->author, $this->realm, [
        ['kind' => 'node', 'key' => 'me', 'proposal' => ['label' => 'Person', 'properties' => ['name' => 'Bas']]],
        ['kind' => 'node', 'key' => 'bjork', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'Björk']], 'suggested_match' => ['id' => $bjorkId, 'label' => 'Artist', 'name' => 'Björk']],
        ['kind' => 'edge', 'key' => 'me-LIKES->bjork', 'proposal' => ['from' => 'me', 'type' => 'LIKES', 'to' => 'bjork', 'valid_from' => null], 'confidence' => 0.8],
    ]);
    app(ExtractionReview::class)->link($this->author, $extraction->items()->where('key', 'bjork')->sole());
    app(ExtractionReview::class)->approveAll($this->author, $extraction);

    $counts = app(GraphRebuilder::class)->rebuild($this->realm);

    $rows = test()->graph()->run('MATCH (:Person {realm_id: $r})-[l:LIKES]->(a:Artist) RETURN a.id AS id, a.name AS name, l.confidence AS confidence', ['r' => $this->realm->id]);
    expect($counts['facts'])->toBe(3)
        ->and($rows->count())->toBe(1)
        ->and($rows->first()->get('id'))->toBe($bjorkId)
        ->and($rows->first()->get('name'))->toBe('Björk')
        ->and($rows->first()->get('confidence'))->toBe(0.8);
});
