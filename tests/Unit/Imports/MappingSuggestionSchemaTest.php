<?php

use App\Imports\Suggestion\MappingSuggestionSchema;
use App\ModelProviders\JsonSchemaValidator;

/**
 * A full valid mapping suggestion reply for a Discogs collection export, with the given top-level fields replaced.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function suggestionReply(array $overrides = []): array
{
    return [...[
        'description' => 'Vinyl collection export',
        'columns' => [
            ['header' => 'Artist', 'target' => 'Artist.name', 'reason' => 'Names of the artists'],
            ['header' => 'release_id', 'target' => 'Work.external_ids', 'source' => 'discogs', 'reason' => 'Discogs release ids'],
            ['header' => 'Notes', 'target' => 'skip', 'reason' => 'Free text that fits nowhere'],
        ],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'fixed' => [
            ['label' => 'Collection', 'id' => 'collection-vinyl', 'name' => 'Vinyl Collection', 'type' => 'PART_OF', 'direction' => 'out', 'mapped' => 'Work'],
            ['label' => 'Organization', 'name' => 'New Label', 'type' => 'RELEASED', 'direction' => 'in', 'mapped' => 'Work'],
        ],
        'owner' => ['relation' => 'OWNS'],
    ], ...$overrides];
}

beforeEach(function () {
    $this->schema = new MappingSuggestionSchema(new JsonSchemaValidator());
});

it('accepts a full valid reply, also without an owner', function () {
    expect($this->schema->validate(suggestionReply()))->toBe([])
        ->and($this->schema->validate(suggestionReply(['owner' => null])))->toBe([]);
});

it('returns an error for a missing description', function () {
    $reply = suggestionReply();
    unset($reply['description']);

    expect($this->schema->validate($reply))->toBe(['$: missing required property "description"']);
});

it('returns an error for a column without a header or target', function () {
    $reply = suggestionReply(['columns' => [['target' => 'Artist.name', 'reason' => 'x'], ['header' => 'Title', 'reason' => 'x']]]);

    expect($this->schema->validate($reply))->toBe([
        '$.columns[0]: missing required property "header"',
        '$.columns[1]: missing required property "target"',
    ]);
});

it('returns an error for a target that is neither Label.property nor skip', function () {
    $reply = suggestionReply(['columns' => [['header' => 'Artist', 'target' => 'artist name', 'reason' => 'x']]]);

    expect($this->schema->validate($reply))->toHaveCount(1)
        ->and($this->schema->validate($reply)[0])->toStartWith('$.columns[0].target: must match');
});

it('returns an error for an unknown direction', function () {
    $fixed = suggestionReply()['fixed'];
    $fixed[0]['direction'] = 'sideways';

    expect($this->schema->validate(suggestionReply(['fixed' => $fixed])))->toBe(['$.fixed[0].direction: must be one of out, in']);
});

it('returns an error for a reply that is not an object', function (mixed $reply) {
    expect($this->schema->validate($reply))->toBe(['$: must be of type object']);
})->with([[['a', 'b']], ['text'], [null]]);
