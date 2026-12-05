<?php

use App\Querying\ToolResult;

it('encodes the data as compact JSON with its citable items', function () {
    $node = ['id' => 'p-1', 'label' => 'Person', 'name' => 'Bas', 'origin' => 'user'];

    $result = ToolResult::data(['name' => 'Bas', 'url' => 'a/b', 'city' => 'Zoë'], nodes: [$node]);

    expect($result->payload)->toBe('{"name":"Bas","url":"a/b","city":"Zoë"}')
        ->and($result->nodes)->toBe([$node])
        ->and($result->error)->toBeFalse()
        ->and($result->truncated)->toBeFalse();
});

it('cuts a payload above the character limit and notes it', function () {
    config(['ithildin.agent.max_tool_result_chars' => 50]);

    $result = ToolResult::data(['text' => str_repeat('é', 200)]);

    expect($result->truncated)->toBeTrue()
        ->and(mb_strlen($result->payload))->toBeGreaterThan(50)
        ->and(mb_substr($result->payload, 0, 50))->toBe(mb_substr('{"text":"'.str_repeat('é', 200), 0, 50))
        ->and($result->payload)->toContain('truncated')
        ->and($result->payload)->toContain('50 characters');
});

it('does not cut a payload of exactly the limit', function () {
    config(['ithildin.agent.max_tool_result_chars' => 13]);

    $result = ToolResult::data(['a' => 'bcdef']);

    expect($result->payload)->toBe('{"a":"bcdef"}')->and($result->truncated)->toBeFalse();
});

it('cuts at 6000 characters when the limit is not configured', function () {
    config(['ithildin.agent' => []]);

    $result = ToolResult::data(['text' => str_repeat('x', 7000)]);

    expect($result->truncated)->toBeTrue()
        ->and($result->payload)->toStartWith('{"text":"'.str_repeat('x', 5991))
        ->and($result->payload)->toContain('6000 characters');
});

it('gives an error result that cites nothing', function () {
    $result = ToolResult::error('Not found.');

    expect($result->payload)->toBe('{"error":"Not found."}')
        ->and($result->error)->toBeTrue()
        ->and([$result->nodes, $result->edges, $result->notes])->toBe([[], [], []]);
});
