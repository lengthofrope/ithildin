<?php

use App\Imports\EntityMatcher;
use App\Imports\MatchStatus;
use App\Imports\NameNormaliser;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->uploader = User::factory()->create();
    app(MembershipManager::class)->add($this->uploader, $this->realm, RealmRole::Contributor);
});

/**
 * Put a node with the given label and properties into the test graph, mentioned by a note of the given visibility and
 * author (the uploader when null), with the mention closed at the given moment when one is given.
 *
 * @param array<string, mixed> $properties
 */
function matcherNode(string $label, string $id, Realm $realm, array $properties, NoteVisibility $visibility = NoteVisibility::Shared, ?User $author = null, ?string $closedAt = null): void
{
    test()->graph()->run(
        "CREATE (n:`{$label}` {id: \$id, realm_id: \$realmId}) SET n += \$properties
        CREATE (n)-[m:MENTIONED_IN {realm_id: \$realmId, visibility: \$visibility, author_id: \$authorId, valid_from: datetime('2010-01-01T00:00:00Z')}]->(:Note {id: 'note-' + \$id, realm_id: \$realmId})
        SET m.valid_to = CASE WHEN \$closedAt IS NULL THEN null ELSE datetime(\$closedAt) END",
        [
            'id' => $id,
            'realmId' => $realm->id,
            'properties' => $properties,
            'visibility' => $visibility->value,
            'authorId' => ($author ?? test()->uploader)->id,
            'closedAt' => $closedAt,
        ],
    );
}

/**
 * Match as the uploader in the realm of the test.
 *
 * @param array<string, string> $externalIds
 */
function matchAsUploader(string $label, string $name, array $externalIds = []): \App\Imports\EntityMatch
{
    return app(EntityMatcher::class)->match(test()->uploader, test()->realm, $label, $name, $externalIds);
}

it('normalises names to lowercase, trimmed, collapsed whitespace without diacritics', function () {
    expect((new NameNormaliser())->normalise("  Björk   Guðmundsdóttir\t "))->toBe('bjork gudmundsdottir')
        ->and((new NameNormaliser())->normalise('Sigur Rós'))->toBe('sigur ros')
        ->and((new NameNormaliser())->normalise('NOVA'))->toBe('nova');
});

it('finds no candidate for an entity the realm does not hold', function () {
    $match = matchAsUploader('Artist', 'Nova');

    expect($match->status)->toBe(MatchStatus::New)
        ->and($match->candidates)->toBe([]);
});

it('matches one node by normalised name', function () {
    matcherNode('Artist', 'a-1', $this->realm, ['name' => 'Sigur Rós']);

    $match = matchAsUploader('Artist', '  sigur   ros ');

    expect($match->status)->toBe(MatchStatus::Matched)
        ->and($match->id())->toBe('a-1');
});

it('matches one node by an alias', function () {
    matcherNode('Artist', 'a-1', $this->realm, ['name' => 'The Artist', 'aliases' => ['Prince', 'TAFKAP']]);

    $match = matchAsUploader('Artist', 'prince');

    expect($match->status)->toBe(MatchStatus::Matched)
        ->and($match->id())->toBe('a-1');
});

it('matches by external id before the name', function () {
    matcherNode('Work', 'w-1', $this->realm, ['title' => 'Other title', 'external_ids' => ['discogs:100001']]);
    matcherNode('Work', 'w-2', $this->realm, ['title' => 'Album 1']);

    $match = matchAsUploader('Work', 'Album 1', ['discogs' => '100001']);

    expect($match->status)->toBe(MatchStatus::Matched)
        ->and($match->id())->toBe('w-1');
});

it('is a conflict listing the candidates when two nodes share the name', function () {
    matcherNode('Artist', 'a-1', $this->realm, ['name' => 'Nova']);
    matcherNode('Artist', 'a-2', $this->realm, ['name' => 'Nova', 'aliases' => ['Nova (2)']]);

    $match = matchAsUploader('Artist', 'Nova');

    expect($match->status)->toBe(MatchStatus::Conflict)
        ->and(array_column($match->candidates, 'id'))->toBe(['a-1', 'a-2'])
        ->and($match->candidates[0])->toBe(['id' => 'a-1', 'name' => 'Nova', 'aliases' => [], 'external_ids' => []])
        ->and($match->id())->toBeNull();
});

it('is a conflict when the one same-name node has another external id of the same source', function () {
    matcherNode('Work', 'w-1', $this->realm, ['title' => 'Album 1', 'external_ids' => ['discogs:999']]);

    $match = matchAsUploader('Work', 'Album 1', ['discogs' => '100001']);

    expect($match->status)->toBe(MatchStatus::Conflict)
        ->and(array_column($match->candidates, 'id'))->toBe(['w-1']);
});

it('matches a same-name node with an external id of another source', function () {
    matcherNode('Work', 'w-1', $this->realm, ['title' => 'Album 1', 'external_ids' => ['musicbrainz:abc']]);

    $match = matchAsUploader('Work', 'Album 1', ['discogs' => '100001']);

    expect($match->status)->toBe(MatchStatus::Matched)
        ->and($match->id())->toBe('w-1');
});

it('ignores nodes of other realms and other labels', function () {
    matcherNode('Artist', 'a-1', Realm::factory()->create(), ['name' => 'Nova']);
    matcherNode('Person', 'p-1', $this->realm, ['name' => 'Nova']);

    $match = matchAsUploader('Artist', 'Nova');

    expect($match->status)->toBe(MatchStatus::New);
});

it('does not match a node only another member\'s private note mentions', function () {
    $other = User::factory()->create();
    app(MembershipManager::class)->add($other, $this->realm, RealmRole::Contributor);
    matcherNode('Artist', 'a-1', $this->realm, ['name' => 'Nova'], NoteVisibility::Private, $other);

    expect(matchAsUploader('Artist', 'Nova')->status)->toBe(MatchStatus::New);
});

it('does not match a node reached only through a closed edge', function () {
    matcherNode('Artist', 'a-1', $this->realm, ['name' => 'Nova'], closedAt: '2015-01-01T00:00:00Z');

    expect(matchAsUploader('Artist', 'Nova')->status)->toBe(MatchStatus::New);
});

it('matches nothing for a user without access to the realm', function () {
    matcherNode('Artist', 'a-1', $this->realm, ['name' => 'Nova']);

    expect(app(EntityMatcher::class)->match(User::factory()->create(), $this->realm, 'Artist', 'Nova', [])->status)->toBe(MatchStatus::New);
});
