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

it('averages recall per question type', function () {
    $averages = (new RecallAtK(5))->averagePerType([
        ['type' => 'path', 'recall' => 1.0],
        ['type' => 'temporal', 'recall' => 0.25],
        ['type' => 'path', 'recall' => 0.5],
    ]);

    expect($averages)->toBe(['path' => 0.75, 'temporal' => 0.25]);
});

it('leaves n/a questions out of the average of their type', function () {
    $averages = (new RecallAtK(5))->averagePerType([
        ['type' => 'path', 'recall' => 0.5],
        ['type' => 'path', 'recall' => null],
    ]);

    expect($averages)->toBe(['path' => 0.5]);
});

it('gives n/a for a type whose questions all expect no notes', function () {
    $averages = (new RecallAtK(5))->averagePerType([
        ['type' => 'discovery', 'recall' => null],
        ['type' => 'discovery', 'recall' => null],
    ]);

    expect($averages)->toBe(['discovery' => null]);
});
