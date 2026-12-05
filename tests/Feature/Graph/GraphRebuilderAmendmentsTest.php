<?php

use App\Graph\GraphAmendments;
use App\Graph\GraphRebuilder;
use App\Graph\ManualEntry;
use App\Models\GraphAmendment;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->admin = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $this->realm, RealmRole::RealmAdmin);
});

/**
 * Enter "Bob LIVES_IN Utrecht" by hand and return the note id and the edge id.
 *
 * @return array{note: string, edge: string}
 */
function amendedLivesIn(User $admin, Realm $realm, string $place = 'Utrecht'): array
{
    $fact = app(ManualEntry::class)->addFact($admin, $realm, ['label' => 'Person', 'name' => 'Bob'], 'LIVES_IN', ['label' => 'Place', 'name' => $place]);
    $edge = test()->graph()->run('MATCH ()-[r:LIVES_IN {source_note_id: $n}]->() RETURN r.id AS id', ['n' => $fact->note_id])->first()->get('id');

    return ['note' => $fact->note_id, 'edge' => $edge];
}

/**
 * Every edge of the realm as "type|from|to|id|valid_to|closed_by_amendment", sorted.
 *
 * @return list<string>
 */
function amendedEdges(int $realmId): array
{
    $edges = collect(test()->graph()->run(
        'MATCH (a)-[r {realm_id: $r}]->(b) RETURN type(r) AS t, a.id AS a, b.id AS b, r.id AS id, toString(r.valid_to) AS vt, r.closed_by_amendment AS c',
        ['r' => $realmId],
    ))->map(fn ($row) => implode('|', [$row->get('t'), $row->get('a'), $row->get('b'), $row->get('id') ?? '', $row->get('vt') ?? '', $row->get('c') ?? '']))->sort()->values()->all();

    return $edges;
}

it('closes the same edges with the same ids again after a rebuild', function () {
    $fact = amendedLivesIn($this->admin, $this->realm);
    $amendment = app(GraphAmendments::class)->close($this->admin, $this->realm, $fact['edge'], CarbonImmutable::now()->addDay());
    $before = amendedEdges($this->realm->id);

    app(GraphRebuilder::class)->rebuild($this->realm);

    expect(amendedEdges($this->realm->id))->toBe($before)
        ->and(implode("\n", $before))->toContain("{$fact['edge']}|")
        ->and(implode("\n", $before))->toContain("|{$amendment->id}");
});

it('replays amendments in time order with facts written after them', function () {
    $this->travelTo(CarbonImmutable::parse('2026-01-01T10:00:00Z'));
    $first = amendedLivesIn($this->admin, $this->realm);
    $this->travelTo(CarbonImmutable::parse('2026-02-01T10:00:00Z'));
    app(GraphAmendments::class)->close($this->admin, $this->realm, $first['edge'], CarbonImmutable::parse('2026-02-01T00:00:00Z'));
    $this->travelTo(CarbonImmutable::parse('2026-03-01T10:00:00Z'));
    $second = amendedLivesIn($this->admin, $this->realm, 'Leiden');
    $before = amendedEdges($this->realm->id);

    app(GraphRebuilder::class)->rebuild($this->realm);

    $open = test()->graph()->run('MATCH ()-[r:LIVES_IN {realm_id: $r}]->() WHERE r.valid_to IS NULL RETURN r.id AS id', ['r' => $this->realm->id]);

    expect(amendedEdges($this->realm->id))->toBe($before)
        ->and($open->count())->toBe(1)
        ->and($open->first()->get('id'))->toBe($second['edge']);
});

it('gives ids to edges written before edges had ids', function () {
    amendedLivesIn($this->admin, $this->realm);
    test()->graph()->run('MATCH ()-[r {realm_id: $r}]->() REMOVE r.id', ['r' => $this->realm->id]);

    app(GraphRebuilder::class)->rebuild($this->realm);

    $missing = test()->graph()->run('MATCH ()-[r {realm_id: $r}]->() WHERE r.id IS NULL RETURN count(r) AS c', ['r' => $this->realm->id])->first()->get('c');
    $all = test()->graph()->run('MATCH ()-[r {realm_id: $r}]->() RETURN count(r) AS c', ['r' => $this->realm->id])->first()->get('c');

    expect($missing)->toBe(0)->and($all)->toBeGreaterThan(0);
});

it('skips an amendment whose edge no source writes any more', function () {
    $fact = amendedLivesIn($this->admin, $this->realm);
    app(GraphAmendments::class)->close($this->admin, $this->realm, $fact['edge'], CarbonImmutable::now()->addDay());
    DB::table('notes')->where('id', $fact['note'])->update(['withdrawn_at' => now()]);

    $counts = app(GraphRebuilder::class)->rebuild($this->realm);

    expect($counts['amendments'])->toBe(1)
        ->and(GraphAmendment::query()->count())->toBe(1)
        ->and(test()->graph()->run('MATCH ()-[r:LIVES_IN]->() RETURN count(r) AS c')->first()->get('c'))->toBe(0);
});

it('does not replay amendments of another realm', function () {
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $other, RealmRole::RealmAdmin);
    $foreign = amendedLivesIn($this->admin, $other);
    app(GraphAmendments::class)->close($this->admin, $other, $foreign['edge'], CarbonImmutable::now()->addDay());
    amendedLivesIn($this->admin, $this->realm);

    $counts = app(GraphRebuilder::class)->rebuild($this->realm);

    expect($counts['amendments'])->toBe(0);
});
