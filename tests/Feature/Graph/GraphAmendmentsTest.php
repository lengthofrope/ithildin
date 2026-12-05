<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphAmendmentKind;
use App\Graph\GraphAmendments;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\GraphWriteRefused;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\GraphAmendment;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

const AMENDMENT_NOTE = '0193a6f0-0000-7000-8000-0000000000a1';

beforeEach(function () {
    $this->actor = User::factory()->create();
    $this->realm = Realm::factory()->create();
    $this->edgeId = livesInEdge($this->realm->id);
});

/**
 * Write "p-1 LIVES_IN pl-1" from the test note, valid from 2020, into the realm and return the edge id.
 */
function livesInEdge(int $realmId, string $suffix = '1'): string
{
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $realmId,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, sourceNoteId: substr(AMENDMENT_NOTE, 0, -1).$suffix, confidence: 0.8, validFrom: CarbonImmutable::parse('2020-01-01T00:00:00Z')),
        nodes: [new NodeWrite('Person', "p-{$suffix}", ['name' => 'Bas']), new NodeWrite('Place', "pl-{$suffix}", ['name' => 'Utrecht'])],
        edges: [new EdgeWrite('LIVES_IN', "p-{$suffix}", "pl-{$suffix}")],
    ));

    return test()->graph()->run('MATCH ({id: $p})-[r:LIVES_IN]->() RETURN r.id AS id', ['p' => "p-{$suffix}"])->first()->get('id');
}

/**
 * The properties of the edge with the id, valid_from and valid_to as strings.
 *
 * @return array<string, mixed>
 */
function edgeProperties(string $edgeId): array
{
    $props = test()->graph()->run('MATCH ()-[r {id: $id}]->() RETURN properties(r) AS p, toString(r.valid_from) AS vf, toString(r.valid_to) AS vt', ['id' => $edgeId])->first();

    return [...$props->get('p')->toArray(), 'valid_from' => $props->get('vf'), 'valid_to' => $props->get('vt')];
}

it('records a close amendment and sets valid_to on the edge, changing nothing else', function () {
    $before = edgeProperties($this->edgeId);

    $amendment = app(GraphAmendments::class)->close($this->actor, $this->realm, $this->edgeId, CarbonImmutable::parse('2026-03-01T00:00:00Z'));

    $after = edgeProperties($this->edgeId);

    expect($amendment->kind)->toBe(GraphAmendmentKind::Close)
        ->and($amendment->realm_id)->toBe($this->realm->id)
        ->and($amendment->edge_id)->toBe($this->edgeId)
        ->and($amendment->actor_id)->toBe($this->actor->id)
        ->and($amendment->source_note_id)->toBeNull()
        ->and($amendment->payload['valid_to'])->toStartWith('2026-03-01T00:00:00')
        ->and($after['valid_to'])->toStartWith('2026-03-01T00:00')
        ->and($after['closed_by_amendment'])->toBe($amendment->id)
        ->and(array_diff_key($after, ['valid_to' => 1, 'closed_by_amendment' => 1]))->toBe(array_diff_key($before, ['valid_to' => 1]));
});

it('refuses to close an edge that is already closed', function () {
    $closer = app(GraphAmendments::class);
    $closer->close($this->actor, $this->realm, $this->edgeId, CarbonImmutable::parse('2026-03-01T00:00:00Z'));

    expect(fn () => $closer->close($this->actor, $this->realm, $this->edgeId, CarbonImmutable::parse('2026-04-01T00:00:00Z')))
        ->toThrow(GraphWriteRefused::class);

    expect(GraphAmendment::query()->count())->toBe(1)
        ->and(edgeProperties($this->edgeId)['valid_to'])->toStartWith('2026-03-01');
});

it('refuses to close an unknown edge and records nothing', function () {
    expect(fn () => app(GraphAmendments::class)->close($this->actor, $this->realm, 'no-such-edge', CarbonImmutable::parse('2026-03-01T00:00:00Z')))
        ->toThrow(GraphWriteRefused::class);

    expect(GraphAmendment::query()->count())->toBe(0);
});

it('refuses to close an edge of another realm and records nothing', function () {
    $other = Realm::factory()->create();
    $foreign = livesInEdge($other->id, '2');

    expect(fn () => app(GraphAmendments::class)->close($this->actor, $this->realm, $foreign, CarbonImmutable::parse('2026-03-01T00:00:00Z')))
        ->toThrow(GraphWriteRefused::class);

    expect(GraphAmendment::query()->count())->toBe(0)
        ->and(edgeProperties($foreign)['valid_to'])->toBeNull();
});

it('refuses an end of validity that is not after the start', function () {
    expect(fn () => app(GraphAmendments::class)->close($this->actor, $this->realm, $this->edgeId, CarbonImmutable::parse('2019-01-01T00:00:00Z')))
        ->toThrow(GraphWriteRefused::class);

    expect(GraphAmendment::query()->count())->toBe(0)
        ->and(edgeProperties($this->edgeId)['valid_to'])->toBeNull();
});

it('keeps a closed edge closed when its source is written again', function () {
    app(GraphAmendments::class)->close($this->actor, $this->realm, $this->edgeId, CarbonImmutable::parse('2026-03-01T00:00:00Z'));

    livesInEdge($this->realm->id);

    expect(test()->graph()->run('MATCH ()-[r:LIVES_IN]->() RETURN count(r) AS c')->first()->get('c'))->toBe(1)
        ->and(edgeProperties($this->edgeId)['valid_to'])->toStartWith('2026-03-01');
});

it('closes several edges with one amendment each and writes the given facts first, in one go', function () {
    $second = livesInEdge($this->realm->id, '2');
    $fact = new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, sourceNoteId: substr(AMENDMENT_NOTE, 0, -1).'3', validFrom: CarbonImmutable::parse('2026-03-01T00:00:00Z')),
        nodes: [new NodeWrite('Place', 'pl-new', ['name' => 'Amsterdam'])],
        edges: [new EdgeWrite('LIVES_IN', 'p-1', 'pl-new')],
    );

    $amendments = app(GraphAmendments::class)->closeAll($this->actor, $this->realm, [$second, $this->edgeId], CarbonImmutable::parse('2026-03-01T00:00:00Z'), writes: [$fact]);

    expect($amendments)->toHaveCount(2)
        ->and(array_map(fn (GraphAmendment $amendment) => $amendment->edge_id, $amendments))->toBe([$second, $this->edgeId])
        ->and(GraphAmendment::query()->where('kind', GraphAmendmentKind::Close->value)->count())->toBe(2)
        ->and(edgeProperties($this->edgeId)['valid_to'])->toStartWith('2026-03-01T00:00')
        ->and(edgeProperties($second)['valid_to'])->toStartWith('2026-03-01T00:00')
        ->and($this->graph()->run("MATCH ({id: 'p-1'})-[r:LIVES_IN]->({id: 'pl-new'}) WHERE r.valid_to IS NULL RETURN count(r) AS c")->first()->get('c'))->toBe(1);
});

it('writes only the given facts and records nothing for an empty edge list', function () {
    $fact = new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, sourceNoteId: substr(AMENDMENT_NOTE, 0, -1).'3'),
        nodes: [new NodeWrite('Place', 'pl-new', ['name' => 'Amsterdam'])],
        edges: [],
    );

    expect(app(GraphAmendments::class)->closeAll($this->actor, $this->realm, [], CarbonImmutable::parse('2026-03-01T00:00:00Z'), writes: [$fact]))->toBe([])
        ->and(GraphAmendment::query()->count())->toBe(0)
        ->and($this->graph()->run("MATCH (n {id: 'pl-new'}) RETURN count(n) AS c")->first()->get('c'))->toBe(1);
});

it('leaves neither the facts nor any amendment behind when one closure is refused', function () {
    $closed = livesInEdge($this->realm->id, '2');
    app(GraphAmendments::class)->close($this->actor, $this->realm, $closed, CarbonImmutable::parse('2025-01-01T00:00:00Z'));
    $fact = new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, sourceNoteId: substr(AMENDMENT_NOTE, 0, -1).'3'),
        nodes: [new NodeWrite('Place', 'pl-new', ['name' => 'Amsterdam'])],
        edges: [],
    );

    expect(fn () => app(GraphAmendments::class)->closeAll($this->actor, $this->realm, [$this->edgeId, $closed], CarbonImmutable::parse('2026-03-01T00:00:00Z'), writes: [$fact]))
        ->toThrow(GraphWriteRefused::class);

    expect(GraphAmendment::query()->count())->toBe(1)
        ->and(edgeProperties($this->edgeId))->not->toHaveKey('closed_by_amendment')
        ->and($this->graph()->run("MATCH (n {id: 'pl-new'}) RETURN count(n) AS c")->first()->get('c'))->toBe(0);
});
