<?php

use App\Imports\ImportMapping;

/**
 * A mapping with a fixed collection node as given.
 *
 * @param array<string, string> $fixed
 */
function fixedNodeMapping(array $fixed): array
{
    return [
        'columns' => ['Title' => 'Work.title'],
        'constants' => [['type' => 'PART_OF', 'from' => 'Work', 'to' => $fixed]],
    ];
}

it('keeps the id of a fixed node picked from the graph', function () {
    $mapping = ImportMapping::fromArray(fixedNodeMapping(['label' => 'Collection', 'id' => 'node-1', 'name' => 'Vinyl']));

    expect($mapping->constants()[0]['to'])->toBe(['label' => 'Collection', 'id' => 'node-1', 'name' => 'Vinyl'])
        ->and(ImportMapping::fromArray($mapping->toArray())->constants())->toBe($mapping->constants());
});

it('still takes a fixed node by name', function () {
    $mapping = ImportMapping::fromArray(fixedNodeMapping(['label' => 'Collection', 'name' => ' Vinyl ']));

    expect($mapping->constants()[0]['to'])->toBe(['label' => 'Collection', 'name' => 'Vinyl']);
});
