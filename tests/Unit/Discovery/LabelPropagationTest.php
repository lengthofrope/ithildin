<?php

use App\Discovery\LabelPropagation;

it('finds two groups in two separate triangles', function () {
    $groups = (new LabelPropagation())->groups([
        ['a', 'b', 2], ['b', 'c', 1], ['a', 'c', 3],
        ['x', 'y', 1], ['y', 'z', 1], ['x', 'z', 1],
    ]);

    expect($groups)->toBe([['a', 'b', 'c'], ['x', 'y', 'z']]);
});

it('keeps two dense groups apart when one weak edge joins them', function () {
    $groups = (new LabelPropagation())->groups([
        ['a', 'b', 5], ['b', 'c', 5], ['a', 'c', 5],
        ['x', 'y', 5], ['y', 'z', 5], ['x', 'z', 5],
        ['c', 'x', 1],
    ]);

    expect($groups)->toBe([['a', 'b', 'c'], ['x', 'y', 'z']]);
});

it('returns the same groups whatever order the edges come in', function () {
    $edges = [
        ['p1', 'p2', 2], ['p2', 'p3', 2], ['p1', 'p3', 1],
        ['q1', 'q2', 3], ['q2', 'q3', 1], ['q3', 'q4', 2], ['q1', 'q4', 1],
        ['p3', 'q1', 1],
    ];
    $expected = (new LabelPropagation())->groups($edges);

    foreach (range(1, 10) as $seed) {
        mt_srand($seed);
        $shuffled = $edges;
        shuffle($shuffled);
        $reversed = array_map(fn (array $edge) => [$edge[1], $edge[0], $edge[2]], $shuffled);

        expect((new LabelPropagation())->groups($shuffled))->toBe($expected)
            ->and((new LabelPropagation())->groups($reversed))->toBe($expected);
    }
});

it('orders groups by size, then by their smallest member', function () {
    $groups = (new LabelPropagation())->groups([
        ['m', 'n', 1],
        ['b', 'c', 1], ['c', 'd', 1], ['b', 'd', 1],
        ['e', 'f', 1],
    ]);

    expect($groups)->toBe([['b', 'c', 'd'], ['e', 'f'], ['m', 'n']]);
});

it('stops at the iteration cap on a graph that keeps changing', function () {
    $groups = (new LabelPropagation(maxIterations: 1))->groups([
        ['a', 'b', 1], ['b', 'c', 1], ['c', 'd', 1], ['d', 'e', 1],
    ]);

    expect(array_merge(...$groups))->toEqualCanonicalizing(['a', 'b', 'c', 'd', 'e']);
});

it('ignores edges without weight and self loops', function () {
    expect((new LabelPropagation())->groups([['a', 'b', 0], ['c', 'c', 4]]))->toBe([])
        ->and((new LabelPropagation())->groups([]))->toBe([]);
});

it('refuses an iteration cap below one', function () {
    new LabelPropagation(maxIterations: 0);
})->throws(InvalidArgumentException::class);
