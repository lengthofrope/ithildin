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
