<?php

use App\Querying\ToolArguments;
use App\Querying\ToolResult;

/**
 * A schema with one field of every kind the tools use.
 *
 * @return array<string, mixed>
 */
function toolArgumentsSchema(): array
{
    return [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string'],
            'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 2],
            'score' => ['type' => 'number'],
            'exact' => ['type' => 'boolean'],
            'direction' => ['type' => 'string', 'enum' => ['in', 'out', 'both']],
            'types' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'required' => ['name'],
        'additionalProperties' => false,
    ];
}

it('accepts arguments that match the schema', function () {
    $result = ToolArguments::validate(toolArgumentsSchema(), [
        'name' => 'Bas',
        'depth' => 2,
        'score' => 0.5,
        'exact' => true,
        'direction' => 'out',
        'types' => ['LIKES', 'KNOWS'],
    ]);

    expect($result)->toBeNull();
});

it('accepts an integer where a number is expected', function () {
    expect(ToolArguments::validate(toolArgumentsSchema(), ['name' => 'Bas', 'score' => 3]))->toBeNull();
});

it('refuses invalid arguments with an error result naming the field', function (array $arguments, string $field) {
    $result = ToolArguments::validate(toolArgumentsSchema(), $arguments);

    expect($result)->toBeInstanceOf(ToolResult::class)
        ->and($result->error)->toBeTrue()
        ->and($result->payload)->toContain($field)
        ->and($result->nodes)->toBe([])
        ->and($result->edges)->toBe([])
        ->and($result->notes)->toBe([]);
})->with([
    'missing required key' => [[], 'name'],
    'string expected' => [['name' => 12], 'name'],
    'integer expected' => [['name' => 'Bas', 'depth' => '2'], 'depth'],
    'float for an integer' => [['name' => 'Bas', 'depth' => 1.5], 'depth'],
    'below the minimum' => [['name' => 'Bas', 'depth' => 0], 'depth'],
    'above the maximum' => [['name' => 'Bas', 'depth' => 3], 'depth'],
    'number expected' => [['name' => 'Bas', 'score' => 'high'], 'score'],
    'boolean expected' => [['name' => 'Bas', 'exact' => 'yes'], 'exact'],
    'not in the enum' => [['name' => 'Bas', 'direction' => 'sideways'], 'direction'],
    'array expected' => [['name' => 'Bas', 'types' => 'LIKES'], 'types'],
    'map instead of a list' => [['name' => 'Bas', 'types' => ['a' => 'LIKES']], 'types'],
    'wrong item type' => [['name' => 'Bas', 'types' => ['LIKES', 3]], 'types'],
    'unknown key' => [['name' => 'Bas', 'colour' => 'red'], 'colour'],
]);

it('allows unknown keys when the schema does not forbid them', function () {
    $schema = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];

    expect(ToolArguments::validate($schema, ['name' => 'Bas', 'colour' => 'red']))->toBeNull();
});

it('accepts a value of any type in a union type and names the union when none fits', function () {
    $schema = ['type' => 'object', 'properties' => ['until' => ['type' => ['string', 'null']]]];

    expect(ToolArguments::validate($schema, ['until' => null]))->toBeNull()
        ->and(ToolArguments::validate($schema, ['until' => '2026-01-01']))->toBeNull()
        ->and(ToolArguments::validate($schema, ['until' => 3])?->payload)->toContain('string or null');
});
