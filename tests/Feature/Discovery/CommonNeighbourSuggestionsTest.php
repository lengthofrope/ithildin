<?php

use App\Discovery\CommonNeighbourSuggestions;
use App\Models\DiscoverySuggestion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

require_once __DIR__.'/../../Fixtures/discovery/suggestions.php';

it('suggests the fourth series Alex likes to Sam, scored by their three shared series and based on seven edges', function () {
    $scene = discoveryRealm();
    discoveryAlexAndSam($scene['note']);

    app(CommonNeighbourSuggestions::class)->compute($scene['realm']);

    $suggestions = DiscoverySuggestion::query()->where('realm_id', $scene['realm']->id)->get();
    $expectedBasis = collect(['series-1', 'series-2', 'series-3'])
        ->flatMap(fn (string $series) => [...discoveryEdgeIds('alex', $series), ...discoveryEdgeIds('sam', $series)])
        ->merge(discoveryEdgeIds('alex', 'series-4'))->sort()->values()->all();

    expect($suggestions)->toHaveCount(1)
        ->and($suggestions[0]->for_person_id)->toBe('sam')
        ->and($suggestions[0]->via_person_id)->toBe('alex')
        ->and($suggestions[0]->item_node_id)->toBe('series-4')
        ->and($suggestions[0]->score)->toBe(3)
        ->and($suggestions[0]->computed_at)->not->toBeNull()
        ->and(collect($suggestions[0]->basis_edge_ids)->sort()->values()->all())->toBe($expectedBasis)
        ->and($expectedBasis)->toHaveCount(7);
});

it('suggests nothing when two people share only two series', function () {
    $scene = discoveryRealm();
    discoveryTaste($scene['note'], [
        ...discoveryLikes('alex', ['series-1', 'series-2', 'series-4']),
        ...discoveryLikes('sam', ['series-1', 'series-2']),
    ]);

    app(CommonNeighbourSuggestions::class)->compute($scene['realm']);

    expect(DiscoverySuggestion::query()->count())->toBe(0);
});

it('does not suggest an item the target already has a taste edge to or dislikes', function (string $type) {
    $scene = discoveryRealm();
    discoveryAlexAndSam($scene['note']);
    discoveryTaste($scene['note'], [[$type, 'sam', 'series-4']]);

    app(CommonNeighbourSuggestions::class)->compute($scene['realm']);

    expect(DiscoverySuggestion::query()->count())->toBe(0);
})->with(['LIKES', 'WATCHED', 'LISTENS_TO', 'OWNS', 'DISLIKES']);

it('does not count an edge that is from enrichment, closed, withdrawn or cross-realm', function (string $from, string $to, string $change) {
    $scene = discoveryRealm();
    discoveryAlexAndSam($scene['note']);
    discoveryCypher("MATCH ({id: \$from})-[r]->({id: \$to}) SET {$change}", ['from' => $from, 'to' => $to]);

    app(CommonNeighbourSuggestions::class)->compute($scene['realm']);

    expect(DiscoverySuggestion::query()->count())->toBe(0);
})->with([
    'shared edge from enrichment' => ['sam', 'series-3', "r.origin = 'enrichment'"],
    'shared edge closed' => ['sam', 'series-3', "r.valid_to = datetime('2020-01-01T00:00:00Z')"],
    'shared edge withdrawn' => ['alex', 'series-2', "r.withdrawn_at = '2026-01-01T00:00:00Z'"],
    'shared edge cross-realm' => ['sam', 'series-1', 'r.linked_realm_id = 999'],
    'liked edge from enrichment' => ['alex', 'series-4', "r.origin = 'enrichment'"],
    'liked edge closed' => ['alex', 'series-4', "r.valid_to = datetime('2020-01-01T00:00:00Z')"],
    'liked edge withdrawn' => ['alex', 'series-4', "r.withdrawn_at = '2026-01-01T00:00:00Z'"],
    'liked edge cross-realm' => ['alex', 'series-4', 'r.linked_realm_id = 999'],
]);

it('keeps at most five suggestions per person, highest score first', function () {
    $scene = discoveryRealm();
    discoveryTaste($scene['note'], [
        ...discoveryLikes('sam', ['series-1', 'series-2', 'series-3', 'series-4']),
        ...discoveryLikes('alex', ['series-1', 'series-2', 'series-3', 'series-a1', 'series-a2', 'series-a3', 'series-a4', 'series-a5']),
        ...discoveryLikes('blake', ['series-1', 'series-2', 'series-3', 'series-4', 'series-b1']),
    ]);

    $suggestions = app(CommonNeighbourSuggestions::class)->compute($scene['realm'])->where('for_person_id', 'sam')->values();

    expect($suggestions->map(fn (DiscoverySuggestion $s) => [$s->item_node_id, $s->via_person_id, $s->score])->all())->toBe([
        ['series-b1', 'blake', 4],
        ['series-a1', 'alex', 3],
        ['series-a2', 'alex', 3],
        ['series-a3', 'alex', 3],
        ['series-a4', 'alex', 3],
    ])->and(DiscoverySuggestion::query()->where('for_person_id', 'sam')->count())->toBe(5);
});

it('counts watched, listened and owned works, artists and genres as shared neighbours but suggests only what the other likes', function () {
    $scene = discoveryRealm();
    discoveryTaste($scene['note'], [
        ['WATCHED', 'alex', 'series-1'], ['OWNS', 'sam', 'series-1'],
        ['LISTENS_TO', 'alex', 'genre-jazz'], ['LIKES', 'sam', 'genre-jazz'],
        ['LIKES', 'alex', 'series-2'], ['WATCHED', 'sam', 'series-2'],
        ['WATCHED', 'alex', 'series-5'], ['LIKES', 'alex', 'genre-soul'],
    ]);

    $suggestions = app(CommonNeighbourSuggestions::class)->compute($scene['realm']);

    expect($suggestions->map(fn (DiscoverySuggestion $s) => [$s->for_person_id, $s->item_node_id, $s->score])->all())
        ->toBe([['sam', 'genre-soul', 3]]);
});

it('replaces the realm\'s rows on a recompute and leaves other realms alone', function () {
    $first = discoveryRealm();
    $second = discoveryRealm();
    discoveryAlexAndSam($first['note']);
    discoveryAlexAndSam($second['note'], 'b-');
    $suggestions = app(CommonNeighbourSuggestions::class);
    $suggestions->compute($first['realm']);
    $kept = $suggestions->compute($second['realm'])->sole();
    $replaced = DiscoverySuggestion::query()->where('realm_id', $first['realm']->id)->sole();

    $recomputed = $suggestions->compute($first['realm'])->sole();
    discoveryTaste($first['note'], [['WATCHED', 'sam', 'series-4']]);
    $suggestions->compute($first['realm']);

    expect($recomputed->id)->not->toBe($replaced->id)
        ->and(DiscoverySuggestion::query()->whereKey($replaced->id)->exists())->toBeFalse()
        ->and(DiscoverySuggestion::query()->where('realm_id', $first['realm']->id)->count())->toBe(0)
        ->and(DiscoverySuggestion::query()->where('realm_id', $second['realm']->id)->sole()->id)->toBe($kept->id)
        ->and($kept->for_person_id)->toBe('b-sam')
        ->and($kept->item_node_id)->toBe('series-b-4');
});
