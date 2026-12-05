<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionParser;
use App\Extraction\ExtractionPrompt;
use App\Extraction\ExtractionSchema;
use App\Extraction\ExtractionReview;
use App\Extraction\ExtractionStatus;
use App\Extraction\ParsedExtraction;
use App\Extraction\ReviewDecisionRefused;
use App\Graph\GraphAmendmentKind;
use App\Graph\GraphRebuilder;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use App\Models\GraphAmendment;
use App\Models\Note;
use App\Models\NoteFact;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Parse a response of Bas and Utrecht with the one given edge between them.
 *
 * @param array<string, mixed> $edge the edge fields besides from, type and to
 */
function parseTemporalEdge(array $edge, string $type = 'LIVES_IN'): ParsedExtraction
{
    return app(ExtractionParser::class)->parse([
        'nodes' => [
            ['key' => 'n1', 'id' => null, 'label' => 'Person', 'properties' => ['name' => 'Bas']],
            ['key' => 'n2', 'id' => null, 'label' => 'Place', 'properties' => ['name' => 'Utrecht']],
        ],
        'edges' => [['from' => 'n1', 'type' => $type, 'to' => 'n2', 'confidence' => 0.9, ...$edge]],
        'new_types' => [],
    ], []);
}

/**
 * A schema-valid response with one edge carrying the given extra fields.
 *
 * @param array<string, mixed> $edge
 * @return array<string, mixed>
 */
function temporalResponse(array $edge): array
{
    return [
        'nodes' => [
            ['key' => 'n1', 'id' => null, 'label' => 'Person', 'properties' => ['name' => 'Bas']],
            ['key' => 'n2', 'id' => null, 'label' => 'Place', 'properties' => ['name' => 'Utrecht']],
        ],
        'edges' => [['from' => 'n1', 'type' => 'LIVES_IN', 'to' => 'n2', 'confidence' => 0.9, ...$edge]],
        'new_types' => [],
    ];
}

it('declares ended and valid_to on edges in the schema', function () {
    $edge = app(ExtractionSchema::class)->schema()['properties']['edges']['items'];

    expect($edge['properties']['ended']['type'])->toBe('boolean')
        ->and($edge['properties']['valid_to']['type'])->toBe(['string', 'null'])
        ->and($edge['required'])->toEqualCanonicalizing(['from', 'type', 'to', 'confidence']);
});

it('accepts an edge that ended at a date', function () {
    expect(app(ExtractionSchema::class)->validate(temporalResponse(['ended' => true, 'valid_to' => '2024-06'])))->toBe([]);
});

it('names an ended flag or valid_to of the wrong form', function (array $edge, string $error) {
    expect(app(ExtractionSchema::class)->validate(temporalResponse($edge)))->toContain($error);
})->with([
    'ended as text' => [['ended' => 'yes'], '$.edges[0].ended: must be of type boolean'],
    'valid_to as number' => [['valid_to' => 2024], '$.edges[0].valid_to: must be of type string or null'],
    'valid_to as words' => [['valid_to' => 'last year'], '$.edges[0].valid_to: must match '.ExtractionSchema::VALID_FROM_PATTERN],
]);

it('keeps ended and valid_to on the proposed edge', function () {
    $parsed = parseTemporalEdge(['valid_from' => '2019', 'ended' => true, 'valid_to' => '2024-06-30']);

    expect($parsed->dropped)->toBe([])
        ->and($parsed->items[2]['proposal'])->toBe(['from' => 'n1', 'type' => 'LIVES_IN', 'to' => 'n2', 'valid_from' => '2019', 'ended' => true, 'valid_to' => '2024-06-30']);
});

it('leaves ended and valid_to out of an edge that neither ended nor has an end', function () {
    $parsed = parseTemporalEdge(['valid_from' => null, 'ended' => false, 'valid_to' => null]);

    expect($parsed->items[2]['proposal'])->toBe(['from' => 'n1', 'type' => 'LIVES_IN', 'to' => 'n2', 'valid_from' => null]);
});

it('drops an edge whose valid_to is not a real date', function (string $validTo) {
    $parsed = parseTemporalEdge(['valid_to' => $validTo]);

    expect(array_column($parsed->items, 'kind'))->toBe(['node', 'node'])
        ->and(array_column($parsed->dropped, 'reason', 'key'))->toBe(['n1-LIVES_IN->n2' => "Invalid valid_to \"{$validTo}\"."]);
})->with(['2024-02-30', '2024-13', 'soon']);

it('drops an edge whose valid_to does not lie after its valid_from', function (string $validFrom, string $validTo) {
    $parsed = parseTemporalEdge(['valid_from' => $validFrom, 'valid_to' => $validTo]);

    expect(array_column($parsed->dropped, 'reason', 'key'))->toBe(['n1-LIVES_IN->n2' => "valid_to \"{$validTo}\" does not lie after valid_from \"{$validFrom}\"."]);
})->with([
    'same year' => ['2020', '2020'],
    'earlier' => ['2020-05', '2019-12-31'],
]);

it('explains ended, valid_to and the single types in the prompt', function () {
    $note = Note::factory()->create(['author_id' => User::factory()->create()->id, 'text' => 'I moved to Utrecht.']);
    $system = app(ExtractionPrompt::class)->messages($note, [])[0]['content'];

    expect($system)->toContain('"ended"')
        ->toContain('"valid_to"')
        ->toContain('- LIVES_IN: Person -> Place (one at a time)')
        ->toContain('- PARTNER_OF: Person -> Person (one at a time)')
        ->not->toContain('- LIKES: Person -> Work | Artist | Activity | Place | Organization | Genre | Collection | Event (one at a time)');
});

/**
 * A proposed extraction of a note by the author written at the moment, with the given node and edge items (each with kind, key and proposal).
 *
 * @param list<array<string, mixed>> $items
 */
function temporalExtraction(User $author, Realm $realm, string $text, string $writtenAt, array $items): Extraction
{
    $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id, 'origin' => NoteOrigin::Capture, 'text' => $text, 'created_at' => $writtenAt]);
    $extraction = Extraction::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'status' => ExtractionStatus::Proposed]);

    foreach ($items as $item) {
        $extraction->items()->create(['realm_id' => $realm->id, 'status' => ExtractionItemStatus::Proposed, 'confidence' => 0.9, ...$item]);
    }

    return $extraction;
}

/**
 * The item of the extraction with the key, fresh from the database.
 */
function temporalItem(Extraction $extraction, string $key): ExtractionItem
{
    return $extraction->items()->where('key', $key)->firstOrFail();
}

/**
 * Every LIVES_IN edge of the realm as target name, valid_from date and valid_to date (null when open), ordered by start.
 *
 * @return list<array{to: string, from: string, until: string|null}>
 */
function livesInEdges(Realm $realm): array
{
    $rows = test()->graph()->run(
        'MATCH (:Person)-[r:LIVES_IN {realm_id: $realm}]->(p:Place) RETURN p.name AS to, toString(date(r.valid_from)) AS from, toString(date(r.valid_to)) AS until, r.source_note_id AS note ORDER BY r.valid_from',
        ['realm' => $realm->id],
    );

    return array_map(fn ($row) => ['to' => $row->get('to'), 'from' => $row->get('from'), 'until' => $row->get('until')], iterator_to_array($rows));
}

/**
 * A node item of an extraction.
 *
 * @return array<string, mixed>
 */
function temporalNode(string $key, string $label, string $name): array
{
    return ['kind' => 'node', 'key' => $key, 'proposal' => ['label' => $label, 'properties' => ['name' => $name]]];
}

/**
 * An edge item of an extraction.
 *
 * @param array<string, mixed> $extra ended or valid_to
 * @return array<string, mixed>
 */
function temporalEdgeItem(string $from, string $type, string $to, ?string $validFrom, array $extra = []): array
{
    return ['kind' => 'edge', 'key' => "{$from}-{$type}->{$to}", 'proposal' => ['from' => $from, 'type' => $type, 'to' => $to, 'valid_from' => $validFrom, ...$extra]];
}

describe('review of temporal facts', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->realm = Realm::factory()->create();
        $this->author = User::factory()->create();
        app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
        $this->review = app(ExtractionReview::class);

        $first = temporalExtraction($this->author, $this->realm, 'I live in Utrecht since 2019.', '2019-03-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('c', 'Place', 'Utrecht'),
            temporalEdgeItem('me', 'LIVES_IN', 'c', '2019'),
        ]);
        $this->review->approveAll($this->author, $first);
        $this->bas = $this->review->nodeId(temporalItem($first, 'me'));
        $this->utrecht = $this->review->nodeId(temporalItem($first, 'c'));
        $this->oldEdge = $this->graph()->run('MATCH ()-[r:LIVES_IN]->() RETURN r.id AS id')->first()->get('id');
    });

    it('stores what an edge closes once both its ends are decided', function () {
        $move = temporalExtraction($this->author, $this->realm, 'I moved to Amsterdam in 2024.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('a', 'Place', 'Amsterdam'),
            temporalEdgeItem('me', 'LIVES_IN', 'a', '2024'),
        ]);

        $this->review->link($this->author, temporalItem($move, 'me'), $this->bas);
        expect(temporalItem($move, 'me-LIVES_IN->a')->closes)->toBeNull();

        $this->review->approve($this->author, temporalItem($move, 'a'));

        expect(temporalItem($move, 'me-LIVES_IN->a')->closes)->toBe([['id' => $this->oldEdge, 'description' => 'Bas LIVES_IN Utrecht (since 2019-01-01)']]);
    });

    it('shows what a proposed edge closes on the review screen', function () {
        $move = temporalExtraction($this->author, $this->realm, 'I moved to Amsterdam in 2024.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('a', 'Place', 'Amsterdam'),
            temporalEdgeItem('me', 'LIVES_IN', 'a', '2024'),
        ]);
        $this->review->link($this->author, temporalItem($move, 'me'), $this->bas);
        $this->review->approve($this->author, temporalItem($move, 'a'));

        $this->actingAs($this->author)->get(route('review.show', $move))
            ->assertOk()
            ->assertSee('Closes')
            ->assertSee('Bas LIVES_IN Utrecht (since 2019-01-01)');
    });

    it('closes the replaced fact at the start of the new one and keeps both edges', function () {
        $move = temporalExtraction($this->author, $this->realm, 'I moved to Amsterdam in 2024.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('a', 'Place', 'Amsterdam'),
            temporalEdgeItem('me', 'LIVES_IN', 'a', '2024'),
        ]);
        $this->review->link($this->author, temporalItem($move, 'me'), $this->bas);
        $this->review->approve($this->author, temporalItem($move, 'a'));

        $this->review->approve($this->author, temporalItem($move, 'me-LIVES_IN->a'));

        $amendment = GraphAmendment::query()->where('kind', GraphAmendmentKind::Close->value)->sole();
        $old = $this->graph()->run('MATCH ()-[r {id: $id}]->() RETURN r.source_note_id AS note, r.confidence AS confidence', ['id' => $this->oldEdge])->first();

        expect(livesInEdges($this->realm))->toBe([
            ['to' => 'Utrecht', 'from' => '2019-01-01', 'until' => '2024-01-01'],
            ['to' => 'Amsterdam', 'from' => '2024-01-01', 'until' => null],
        ])
            ->and($amendment->edge_id)->toBe($this->oldEdge)
            ->and($amendment->source_note_id)->toBe($move->note_id)
            ->and($amendment->actor_id)->toBe($this->author->id)
            ->and($old->get('note'))->not->toBe($move->note_id)
            ->and($old->get('note'))->not->toBeNull()
            ->and(temporalItem($move, 'me-LIVES_IN->a')->status)->toBe(ExtractionItemStatus::Approved);
    });

    it('closes the replaced fact at the time the note was written when the new fact has no start', function () {
        $move = temporalExtraction($this->author, $this->realm, 'I live in Amsterdam now.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('a', 'Place', 'Amsterdam'),
            temporalEdgeItem('me', 'LIVES_IN', 'a', null),
        ]);
        $this->review->link($this->author, temporalItem($move, 'me'), $this->bas);
        $this->review->approve($this->author, temporalItem($move, 'a'));

        $this->review->approve($this->author, temporalItem($move, 'me-LIVES_IN->a'));

        expect(GraphAmendment::query()->where('kind', GraphAmendmentKind::Close->value)->sole()->payload['valid_to'])->toStartWith('2024-05-01T10:00:00')
            ->and(livesInEdges($this->realm))->toBe([
                ['to' => 'Utrecht', 'from' => '2019-01-01', 'until' => '2024-05-01'],
                ['to' => 'Amsterdam', 'from' => '2024-05-01', 'until' => null],
            ]);
    });

    it('closes the fact an ended edge names and writes no new edge', function () {
        $end = temporalExtraction($this->author, $this->realm, 'I no longer live in Utrecht since mid 2023.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('c', 'Place', 'Utrecht'),
            temporalEdgeItem('me', 'LIVES_IN', 'c', null, ['ended' => true, 'valid_to' => '2023-06']),
        ]);
        $this->review->link($this->author, temporalItem($end, 'me'), $this->bas);
        $this->review->link($this->author, temporalItem($end, 'c'), $this->utrecht);

        $this->review->approve($this->author, temporalItem($end, 'me-LIVES_IN->c'));

        expect(livesInEdges($this->realm))->toBe([['to' => 'Utrecht', 'from' => '2019-01-01', 'until' => '2023-06-01']])
            ->and(GraphAmendment::query()->where('kind', GraphAmendmentKind::Close->value)->sole()->source_note_id)->toBe($end->note_id)
            ->and(NoteFact::query()->where('note_id', $end->note_id)->get()->filter(fn (NoteFact $fact) => $fact->payload['edges'] !== []))->toHaveCount(0)
            ->and(temporalItem($end, 'me-LIVES_IN->c')->status)->toBe(ExtractionItemStatus::Approved);
    });

    it('closes the fact an ended edge with only a start names at the time the note was written', function () {
        $end = temporalExtraction($this->author, $this->realm, 'I lived in Utrecht since 2019, but not anymore.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('c', 'Place', 'Utrecht'),
            temporalEdgeItem('me', 'LIVES_IN', 'c', '2019', ['ended' => true]),
        ]);
        $this->review->link($this->author, temporalItem($end, 'me'), $this->bas);
        $this->review->link($this->author, temporalItem($end, 'c'), $this->utrecht);

        $this->review->approve($this->author, temporalItem($end, 'me-LIVES_IN->c'));

        expect(GraphAmendment::query()->where('kind', GraphAmendmentKind::Close->value)->sole()->payload['valid_to'])->toStartWith('2024-05-01T10:00:00')
            ->and(livesInEdges($this->realm))->toBe([['to' => 'Utrecht', 'from' => '2019-01-01', 'until' => '2024-05-01']])
            ->and(temporalItem($end, 'me-LIVES_IN->c')->status)->toBe(ExtractionItemStatus::Approved);
    });

    it('shows on the review screen that an edge ends a fact or has an end of its own', function () {
        $end = temporalExtraction($this->author, $this->realm, 'I no longer live in Utrecht since mid 2023, and lived in Paris until 2015.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('c', 'Place', 'Utrecht'),
            temporalNode('p', 'Place', 'Paris'),
            temporalEdgeItem('me', 'LIVES_IN', 'c', null, ['ended' => true, 'valid_to' => '2023-06']),
            temporalEdgeItem('me', 'LIVES_IN', 'p', '2010', ['valid_to' => '2015']),
        ]);

        $this->actingAs($this->author)->get(route('review.show', $end))
            ->assertOk()
            ->assertSee('ends this fact')
            ->assertSee('until 2023-06')
            ->assertSee('until 2015');
    });

    it('refreshes what the open edges close once an edge closed one of those facts', function () {
        $move = temporalExtraction($this->author, $this->realm, 'I left Utrecht mid 2023 and moved to Amsterdam in 2024.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('c', 'Place', 'Utrecht'),
            temporalNode('a', 'Place', 'Amsterdam'),
            temporalEdgeItem('me', 'LIVES_IN', 'c', null, ['ended' => true, 'valid_to' => '2023-06']),
            temporalEdgeItem('me', 'LIVES_IN', 'a', '2024'),
        ]);
        $this->review->link($this->author, temporalItem($move, 'me'), $this->bas);
        $this->review->link($this->author, temporalItem($move, 'c'), $this->utrecht);
        $this->review->approve($this->author, temporalItem($move, 'a'));
        expect(temporalItem($move, 'me-LIVES_IN->a')->closes)->toHaveCount(1);

        $this->review->approve($this->author, temporalItem($move, 'me-LIVES_IN->c'));

        expect(temporalItem($move, 'me-LIVES_IN->a')->closes)->toBe([]);
    });

    it('finds the fact to close through a node that was merged after it was linked', function () {
        $other = temporalExtraction($this->author, $this->realm, 'Bas K. is me.', '2020-01-01 10:00:00', [temporalNode('k', 'Person', 'Bas K.')]);
        $this->review->approveAll($this->author, $other);
        $duplicate = $this->review->nodeId(temporalItem($other, 'k'));
        $move = temporalExtraction($this->author, $this->realm, 'I moved to Amsterdam in 2024.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('a', 'Place', 'Amsterdam'),
            temporalEdgeItem('me', 'LIVES_IN', 'a', '2024'),
        ]);
        $this->review->link($this->author, temporalItem($move, 'me'), $duplicate);
        app(\App\Graph\GraphAmendments::class)->merge($this->author, $this->realm, $this->bas, $duplicate, ['Bas K.']);

        $this->review->approve($this->author, temporalItem($move, 'a'));
        $this->review->approve($this->author, temporalItem($move, 'me-LIVES_IN->a'));

        expect(livesInEdges($this->realm))->toBe([
            ['to' => 'Utrecht', 'from' => '2019-01-01', 'until' => '2024-01-01'],
            ['to' => 'Amsterdam', 'from' => '2024-01-01', 'until' => null],
        ]);
    });

    it('runs the check again at approval with the final ends', function () {
        $move = temporalExtraction($this->author, $this->realm, 'I moved to Amsterdam in 2024.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('a', 'Place', 'Amsterdam'),
            temporalEdgeItem('me', 'LIVES_IN', 'a', '2024'),
        ]);
        $this->review->link($this->author, temporalItem($move, 'me'), $this->bas);
        $this->review->approve($this->author, temporalItem($move, 'a'));
        app(\App\Graph\GraphAmendments::class)->close($this->author, $this->realm, $this->oldEdge, \Carbon\CarbonImmutable::parse('2022-01-01'));

        $this->review->approve($this->author, temporalItem($move, 'me-LIVES_IN->a'));

        expect(temporalItem($move, 'me-LIVES_IN->a')->closes)->toBe([])
            ->and(GraphAmendment::query()->where('kind', GraphAmendmentKind::Close->value)->count())->toBe(1)
            ->and(livesInEdges($this->realm))->toBe([
                ['to' => 'Utrecht', 'from' => '2019-01-01', 'until' => '2022-01-01'],
                ['to' => 'Amsterdam', 'from' => '2024-01-01', 'until' => null],
            ]);
    });

    it('leaves no fact, note fact or amendment behind and keeps the edge proposed when a closure is refused', function () {
        $move = temporalExtraction($this->author, $this->realm, 'I moved to Amsterdam in 2024.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('a', 'Place', 'Amsterdam'),
            temporalEdgeItem('me', 'LIVES_IN', 'a', '2024'),
        ]);
        $this->review->link($this->author, temporalItem($move, 'me'), $this->bas);
        $this->review->approve($this->author, temporalItem($move, 'a'));
        $facts = NoteFact::query()->count();
        GraphAmendment::creating(function () {
            test()->graph()->run('MATCH ()-[r {id: $id}]->() SET r.valid_to = datetime("2023-01-01T00:00:00Z")', ['id' => test()->oldEdge]);
        });

        expect(fn () => $this->review->approve($this->author, temporalItem($move, 'me-LIVES_IN->a')))->toThrow(ReviewDecisionRefused::class);

        expect(temporalItem($move, 'me-LIVES_IN->a')->status)->toBe(ExtractionItemStatus::Proposed)
            ->and(NoteFact::query()->count())->toBe($facts)
            ->and(GraphAmendment::query()->count())->toBe(0)
            ->and($this->graph()->run('MATCH ()-[r:LIVES_IN]->(:Place {name: "Amsterdam"}) RETURN count(r) AS c')->first()->get('c'))->toBe(0);
    });

    it('writes a fact with an end as a fact closed at that end, and closes nothing else', function () {
        $past = temporalExtraction($this->author, $this->realm, 'I lived in Paris from 2010 to 2015.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('p', 'Place', 'Paris'),
            temporalEdgeItem('me', 'LIVES_IN', 'p', '2010', ['valid_to' => '2015']),
        ]);
        $this->review->link($this->author, temporalItem($past, 'me'), $this->bas);
        $this->review->approve($this->author, temporalItem($past, 'p'));

        $this->review->approve($this->author, temporalItem($past, 'me-LIVES_IN->p'));

        expect(livesInEdges($this->realm))->toBe([
            ['to' => 'Paris', 'from' => '2010-01-01', 'until' => '2015-01-01'],
            ['to' => 'Utrecht', 'from' => '2019-01-01', 'until' => null],
        ]);
    });

    it('refuses a fact whose end does not lie after its start', function () {
        $past = temporalExtraction($this->author, $this->realm, 'I lived in Paris until 2015.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('p', 'Place', 'Paris'),
            temporalEdgeItem('me', 'LIVES_IN', 'p', null, ['valid_to' => '2015']),
        ]);
        $this->review->link($this->author, temporalItem($past, 'me'), $this->bas);
        $this->review->approve($this->author, temporalItem($past, 'p'));

        expect(fn () => $this->review->approve($this->author, temporalItem($past, 'me-LIVES_IN->p')))->toThrow(ReviewDecisionRefused::class, 'valid_to');
        expect(temporalItem($past, 'me-LIVES_IN->p')->status)->toBe(ExtractionItemStatus::Proposed);
    });

    it('reproduces the closed and the new edge in a rebuild', function () {
        $move = temporalExtraction($this->author, $this->realm, 'I moved to Amsterdam in 2024.', '2024-05-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('a', 'Place', 'Amsterdam'),
            temporalEdgeItem('me', 'LIVES_IN', 'a', '2024'),
        ]);
        $this->review->link($this->author, temporalItem($move, 'me'), $this->bas);
        $this->review->approve($this->author, temporalItem($move, 'a'));
        $this->review->approve($this->author, temporalItem($move, 'me-LIVES_IN->a'));
        $past = temporalExtraction($this->author, $this->realm, 'I lived in Paris from 2010 to 2015.', '2024-06-01 10:00:00', [
            temporalNode('me', 'Person', 'Bas'),
            temporalNode('p', 'Place', 'Paris'),
            temporalEdgeItem('me', 'LIVES_IN', 'p', '2010', ['valid_to' => '2015']),
        ]);
        $this->review->link($this->author, temporalItem($past, 'me'), $this->bas);
        $this->review->approve($this->author, temporalItem($past, 'p'));
        $this->review->approve($this->author, temporalItem($past, 'me-LIVES_IN->p'));
        $before = livesInEdges($this->realm);
        $ids = $this->graph()->run('MATCH ()-[r:LIVES_IN]->() RETURN r.id AS id ORDER BY id')->map(fn ($row) => $row->get('id'))->toArray();

        app(GraphRebuilder::class)->rebuild($this->realm);

        expect(livesInEdges($this->realm))->toBe($before)
            ->and($before)->toHaveCount(3)
            ->and($this->graph()->run('MATCH ()-[r:LIVES_IN]->() RETURN r.id AS id ORDER BY id')->map(fn ($row) => $row->get('id'))->toArray())->toBe($ids);
    });
});
