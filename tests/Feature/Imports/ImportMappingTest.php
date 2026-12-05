<?php

use App\Graph\UnknownOntologyType;
use App\Imports\ImportMapping;
use App\Imports\InvalidImportMapping;

/**
 * A valid Discogs-like mapping to change per test.
 *
 * @return array<string, mixed>
 */
function discogsMapping(): array
{
    return [
        'columns' => [
            'Artist' => 'Artist.name',
            'Title' => 'Work.title',
            'release_id' => 'Work.external_ids.discogs',
        ],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'constants' => [['type' => 'PART_OF', 'from' => 'Work', 'to' => ['label' => 'Collection', 'name' => 'Vinyl collection']]],
        'check_labels' => ['Artist'],
    ];
}

it('accepts a valid mapping and exposes its parts', function () {
    $mapping = ImportMapping::fromArray(discogsMapping());

    expect($mapping->labels())->toBe(['Artist', 'Work'])
        ->and($mapping->usedColumns())->toBe(['Artist', 'Title', 'release_id'])
        ->and($mapping->targets()['release_id'])->toBe(['label' => 'Work', 'property' => 'external_ids', 'source' => 'discogs'])
        ->and($mapping->targets()['Artist'])->toBe(['label' => 'Artist', 'property' => 'name', 'source' => null])
        ->and($mapping->checkLabels())->toBe(['Artist'])
        ->and($mapping->edges())->toHaveCount(1)
        ->and($mapping->constants()[0]['to'])->toBe(['label' => 'Collection', 'name' => 'Vinyl collection']);
});

it('round trips through an array', function () {
    $mapping = ImportMapping::fromArray(discogsMapping());

    expect(ImportMapping::fromArray($mapping->toArray())->toArray())->toBe($mapping->toArray());
});

it('writes synonyms as their canonical relationship type', function () {
    $data = discogsMapping();
    $data['constants'] = [['type' => 'enjoys', 'from' => ['label' => 'Person', 'name' => 'Bas'], 'to' => 'Work']];

    expect(ImportMapping::fromArray($data)->constants()[0]['type'])->toBe('LIKES');
});

it('rejects unknown ontology types naming them', function (array $change, string $named) {
    $data = array_replace_recursive(discogsMapping(), $change);

    expect(fn () => ImportMapping::fromArray($data))->toThrow(UnknownOntologyType::class, $named);
})->with([
    'label' => [['columns' => ['Title' => 'Album.title']], 'Album'],
    'property' => [['columns' => ['Title' => 'Work.colour']], 'colour'],
    'relationship' => [['edges' => [['type' => 'BEFRIENDS']]], 'BEFRIENDS'],
    'endpoints' => [['edges' => [['type' => 'PARENT_OF']]], 'PARENT_OF'],
    'constant label' => [['constants' => [['to' => ['label' => 'Shelf']]]], 'Shelf'],
]);

it('rejects structural mistakes', function (callable $change, string $message) {
    $data = discogsMapping();
    $data = $change($data);

    expect(fn () => ImportMapping::fromArray($data))->toThrow(InvalidImportMapping::class, $message);
})->with([
    'unconnected label' => [function (array $d) {
        $d['edges'] = [];
        $d['constants'] = [['type' => 'PART_OF', 'from' => 'Work', 'to' => ['label' => 'Collection', 'name' => 'C']]];

        return $d;
    }, 'Artist'],
    'edge to an unmapped label' => [function (array $d) {
        $d['edges'][] = ['type' => 'LIKES', 'from' => 'Person', 'to' => 'Work'];

        return $d;
    }, 'Person'],
    'label without its naming column' => [function (array $d) {
        unset($d['columns']['Title']);

        return $d;
    }, 'Work'],
    'check label that is not mapped' => [function (array $d) {
        $d['check_labels'] = ['Genre'];

        return $d;
    }, 'Genre'],
    'malformed target' => [function (array $d) {
        $d['columns']['Title'] = 'Title';

        return $d;
    }, 'Title'],
    'two columns for one property' => [function (array $d) {
        $d['columns']['Name2'] = 'Work.title';

        return $d;
    }, 'Name2'],
    'no columns' => [fn (array $d) => ['columns' => []], 'column'],
    'constant without a name' => [function (array $d) {
        $d['constants'][0]['to'] = ['label' => 'Collection', 'name' => ''];

        return $d;
    }, 'name'],
    'constant between two fixed nodes' => [function (array $d) {
        $d['constants'][0]['from'] = ['label' => 'Person', 'name' => 'Bas'];
        $d['constants'][0]['to'] = ['label' => 'Collection', 'name' => 'C'];

        return $d;
    }, 'mapped'],
]);

it('follows a swapped ontology', function () {
    config()->set('ontology', require base_path('tests/Fixtures/ontology.php'));

    expect(fn () => ImportMapping::fromArray(discogsMapping()))->toThrow(UnknownOntologyType::class);
});

it('refuses a malformed mapping with InvalidImportMapping', function (array $data) {
    expect(fn () => ImportMapping::fromArray($data))->toThrow(InvalidImportMapping::class);
})->with([
    'columns not a map' => [['columns' => 'Artist.name']],
    'edge without type' => [[...discogsMapping(), 'edges' => [['from' => 'Artist', 'to' => 'Work']]]],
    'edge not an array' => [[...discogsMapping(), 'edges' => ['MADE']]],
    'constant without to' => [[...discogsMapping(), 'constants' => [['type' => 'PART_OF', 'from' => 'Work']]]],
    'check labels not a list' => [[...discogsMapping(), 'check_labels' => 'Artist']],
]);
