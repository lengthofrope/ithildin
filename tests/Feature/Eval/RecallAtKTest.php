<?php

use App\Eval\RecallAtK;

it('divides the expected notes found in the retrieved top k by the expected notes', function () {
    $recall = (new RecallAtK(3))->forQuestion(['a', 'b', 'c', 'd'], ['b', 'x', 'd']);

    expect($recall)->toBe(0.5);
});

it('ignores expected notes retrieved below the top k', function () {
    $recall = (new RecallAtK(2))->forQuestion(['a', 'b'], ['x', 'a', 'b']);

    expect($recall)->toBe(0.5);
});

it('gives no recall for a question without expected notes', function () {
    $recall = (new RecallAtK(5))->forQuestion([], ['a', 'b']);

    expect($recall)->toBeNull();
});
