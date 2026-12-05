<?php

use App\Retrieval\ReciprocalRankFusion;

it('orders the ids by their summed reciprocal rank with k = 60', function () {
    $merged = ReciprocalRankFusion::merge([['a', 'b', 'c'], ['c', 'a']]);

    expect(array_column($merged, 'id'))->toBe(['a', 'c', 'b'])
        ->and($merged[0]['score'])->toEqualWithDelta(1 / 61 + 1 / 62, 1e-12)
        ->and($merged[1]['score'])->toEqualWithDelta(1 / 63 + 1 / 61, 1e-12)
        ->and($merged[2]['score'])->toEqualWithDelta(1 / 62, 1e-12);
});

it('keeps an id found by only one ranking', function () {
    expect(array_column(ReciprocalRankFusion::merge([['a'], ['b', 'c']]), 'id'))->toBe(['a', 'b', 'c']);
});

it('breaks ties by id', function () {
    expect(array_column(ReciprocalRankFusion::merge([['b', 'a'], ['a', 'b']]), 'id'))->toBe(['a', 'b']);
});

it('takes another k', function () {
    expect(ReciprocalRankFusion::merge([['a']], 0)[0]['score'])->toBe(1.0);
});

it('keeps numeric ids as strings', function () {
    expect(ReciprocalRankFusion::merge([['10', '9']]))->toBe([
        ['id' => '10', 'score' => 1 / 61],
        ['id' => '9', 'score' => 1 / 62],
    ]);
});

it('returns nothing for no rankings or empty ones', function () {
    expect(ReciprocalRankFusion::merge([]))->toBe([])
        ->and(ReciprocalRankFusion::merge([[], []]))->toBe([]);
});
