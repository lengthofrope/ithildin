<?php

use App\Imports\EntityMatcher;
use App\Imports\MatchStatus;
use App\Imports\NameNormaliser;
use Tests\Support\RefreshesGraph;

uses(RefreshesGraph::class);

/**
 * Put a node with the given label and properties into the test graph.
 *
 * @param array<string, mixed> $properties
 */
function matcherNode(string $label, string $id, int $realmId, array $properties): void
{
    test()->graph()->run(
        "CREATE (n:`{$label}` {id: \$id, realm_id: \$realmId}) SET n += \$properties",
        ['id' => $id, 'realmId' => $realmId, 'properties' => $properties],
    );
}

it('normalises names to lowercase, trimmed, collapsed whitespace without diacritics', function () {
    expect((new NameNormaliser())->normalise("  Björk   Guðmundsdóttir\t "))->toBe('bjork gudmundsdottir')
        ->and((new NameNormaliser())->normalise('Sigur Rós'))->toBe('sigur ros')
        ->and((new NameNormaliser())->normalise('NOVA'))->toBe('nova');
});

it('finds no candidate for an entity the realm does not hold', function () {
    $match = app(EntityMatcher::class)->match(1, 'Artist', 'Nova', []);

    expect($match->status)->toBe(MatchStatus::New)
        ->and($match->candidates)->toBe([]);
});

it('matches one node by normalised name', function () {
    matcherNode('Artist', 'a-1', 1, ['name' => 'Sigur Rós']);

    $match = app(EntityMatcher::class)->match(1, 'Artist', '  sigur   ros ', []);

    expect($match->status)->toBe(MatchStatus::Matched)
        ->and($match->id())->toBe('a-1');
});

it('matches one node by an alias', function () {
    matcherNode('Artist', 'a-1', 1, ['name' => 'The Artist', 'aliases' => ['Prince', 'TAFKAP']]);

    $match = app(EntityMatcher::class)->match(1, 'Artist', 'prince', []);

    expect($match->status)->toBe(MatchStatus::Matched)
        ->and($match->id())->toBe('a-1');
});

it('matches by external id before the name', function () {
    matcherNode('Work', 'w-1', 1, ['title' => 'Other title', 'external_ids' => ['discogs:100001']]);
    matcherNode('Work', 'w-2', 1, ['title' => 'Album 1']);

    $match = app(EntityMatcher::class)->match(1, 'Work', 'Album 1', ['discogs' => '100001']);

    expect($match->status)->toBe(MatchStatus::Matched)
        ->and($match->id())->toBe('w-1');
});

it('is a conflict listing the candidates when two nodes share the name', function () {
    matcherNode('Artist', 'a-1', 1, ['name' => 'Nova']);
    matcherNode('Artist', 'a-2', 1, ['name' => 'Nova', 'aliases' => ['Nova (2)']]);

    $match = app(EntityMatcher::class)->match(1, 'Artist', 'Nova', []);

    expect($match->status)->toBe(MatchStatus::Conflict)
        ->and(array_column($match->candidates, 'id'))->toBe(['a-1', 'a-2'])
        ->and($match->candidates[0])->toBe(['id' => 'a-1', 'name' => 'Nova', 'aliases' => [], 'external_ids' => []])
        ->and($match->id())->toBeNull();
});

it('is a conflict when the one same-name node has another external id of the same source', function () {
    matcherNode('Work', 'w-1', 1, ['title' => 'Album 1', 'external_ids' => ['discogs:999']]);

    $match = app(EntityMatcher::class)->match(1, 'Work', 'Album 1', ['discogs' => '100001']);

    expect($match->status)->toBe(MatchStatus::Conflict)
        ->and(array_column($match->candidates, 'id'))->toBe(['w-1']);
});

it('matches a same-name node with an external id of another source', function () {
    matcherNode('Work', 'w-1', 1, ['title' => 'Album 1', 'external_ids' => ['musicbrainz:abc']]);

    $match = app(EntityMatcher::class)->match(1, 'Work', 'Album 1', ['discogs' => '100001']);

    expect($match->status)->toBe(MatchStatus::Matched)
        ->and($match->id())->toBe('w-1');
});

it('ignores nodes of other realms and other labels', function () {
    matcherNode('Artist', 'a-1', 2, ['name' => 'Nova']);
    matcherNode('Person', 'p-1', 1, ['name' => 'Nova']);

    $match = app(EntityMatcher::class)->match(1, 'Artist', 'Nova', []);

    expect($match->status)->toBe(MatchStatus::New);
});
