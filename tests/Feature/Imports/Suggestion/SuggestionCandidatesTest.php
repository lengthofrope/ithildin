<?php

use App\Imports\Suggestion\SuggestionCandidates;
use App\Imports\Suggestion\SuggestionSample;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->otherRealm = Realm::factory()->create();
    $this->uploader = User::factory()->create();
    $this->other = User::factory()->create();
    app(MembershipManager::class)->add($this->uploader, $this->realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($this->other, $this->realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($this->other, $this->otherRealm, RealmRole::Contributor);
});

/**
 * Put a node into the test graph, mentioned by a note of the given visibility and author (the uploader when null).
 *
 * @param array<string, mixed> $properties
 */
function candidateNode(string $label, string $id, Realm $realm, array $properties, NoteVisibility $visibility = NoteVisibility::Shared, ?User $author = null): void
{
    test()->graph()->run(
        "CREATE (n:`{$label}` {id: \$id, realm_id: \$realmId}) SET n += \$properties
        CREATE (n)-[:MENTIONED_IN {realm_id: \$realmId, visibility: \$visibility, author_id: \$authorId, valid_from: datetime('2010-01-01T00:00:00Z')}]->(:Note {id: 'note-' + \$id, realm_id: \$realmId})",
        [
            'id' => $id,
            'realmId' => $realm->id,
            'properties' => $properties,
            'visibility' => $visibility->value,
            'authorId' => ($author ?? test()->uploader)->id,
        ],
    );
}

/**
 * Link the user to the person node in the realm.
 */
function linkCandidatePerson(User $user, Realm $realm, string $nodeId): void
{
    RealmMembership::where('user_id', $user->id)->where('realm_id', $realm->id)->update(['person_node_id' => $nodeId]);
}

/**
 * The candidates for the uploader in the test realm and the sample.
 *
 * @param list<string> $headers
 * @param list<array<string, string>> $rows
 * @return array{person: array{id: string, label: string, name: string}|null, collections: list<array{id: string, label: string, name: string}>, matches: list<array{value: string, column: string, id: string, label: string, name: string}>}
 */
function uploaderCandidates(array $headers = ['Artist'], array $rows = []): array
{
    return app(SuggestionCandidates::class)->for(test()->uploader, test()->realm, new SuggestionSample($headers, $rows));
}

it('names the linked person of the user', function () {
    candidateNode('Person', 'person-bas', $this->realm, ['name' => 'Bas']);
    linkCandidatePerson($this->uploader, $this->realm, 'person-bas');

    expect(uploaderCandidates()['person'])->toBe(['id' => 'person-bas', 'label' => 'Person', 'name' => 'Bas']);
});

it('names no person without a link', function () {
    candidateNode('Person', 'person-bas', $this->realm, ['name' => 'Bas']);

    expect(uploaderCandidates()['person'])->toBeNull();
});

it('names at most 20 visible collections of the realm by name', function () {
    for ($number = 1; $number <= 25; $number++) {
        candidateNode('Collection', "collection-{$number}", $this->realm, ['name' => sprintf('Collection %02d', $number)]);
    }

    $collections = uploaderCandidates()['collections'];

    expect($collections)->toHaveCount(20)
        ->and($collections[0])->toBe(['id' => 'collection-1', 'label' => 'Collection', 'name' => 'Collection 01'])
        ->and($collections[19]['name'])->toBe('Collection 20');
});

it('names the visible node a sample value matches by name, alias or external id, with the value and column', function () {
    candidateNode('Artist', 'artist-nova', $this->realm, ['name' => 'Nova', 'aliases' => ['NOVA Band']]);
    candidateNode('Work', 'work-night', $this->realm, ['title' => 'Night Signals', 'external_ids' => ['discogs:12345']]);
    candidateNode('Organization', 'org-moth', $this->realm, ['name' => 'Moth Records']);

    $matches = uploaderCandidates(['Artist', 'release_id', 'Label'], [
        ['Artist' => 'nova band', 'release_id' => '12345', 'Label' => 'Moth Records'],
        ['Artist' => 'Unknown', 'release_id' => '99999', 'Label' => 'Moth Records'],
    ])['matches'];

    expect($matches)->toBe([
        ['value' => 'nova band', 'column' => 'Artist', 'id' => 'artist-nova', 'label' => 'Artist', 'name' => 'Nova'],
        ['value' => '12345', 'column' => 'release_id', 'id' => 'work-night', 'label' => 'Work', 'name' => 'Night Signals'],
        ['value' => 'Moth Records', 'column' => 'Label', 'id' => 'org-moth', 'label' => 'Organization', 'name' => 'Moth Records'],
    ]);
});

it('looks up at most 40 distinct sample values', function () {
    $headers = ['A', 'B', 'C', 'D', 'E'];
    $rows = [];

    for ($row = 1; $row <= 10; $row++) {
        $cells = [];

        foreach ($headers as $header) {
            $cells[$header] = "{$header} {$row}";
            candidateNode('Artist', "artist-{$header}-{$row}", $this->realm, ['name' => "{$header} {$row}"]);
        }

        $rows[] = $cells;
    }

    $matches = uploaderCandidates($headers, $rows)['matches'];

    expect($matches)->toHaveCount(40)
        ->and(array_values(array_unique(array_column($matches, 'column'))))->toBe(['A', 'B', 'C', 'D']);
});

it('never names a node of another realm, a node only a private note of someone else supports, or an invisible linked person', function () {
    candidateNode('Collection', 'collection-other-realm', $this->otherRealm, ['name' => 'Vinyl'], author: $this->other);
    candidateNode('Artist', 'artist-other-realm', $this->otherRealm, ['name' => 'Nova'], author: $this->other);
    candidateNode('Collection', 'collection-private', $this->realm, ['name' => 'Secret'], NoteVisibility::Private, $this->other);
    candidateNode('Artist', 'artist-private', $this->realm, ['name' => 'Delta Moth'], NoteVisibility::Private, $this->other);
    candidateNode('Person', 'person-private', $this->realm, ['name' => 'Bas'], NoteVisibility::Private, $this->other);
    linkCandidatePerson($this->uploader, $this->realm, 'person-private');

    $candidates = uploaderCandidates(['Artist'], [['Artist' => 'Nova'], ['Artist' => 'Delta Moth']]);

    expect($candidates)->toBe(['person' => null, 'collections' => [], 'matches' => []]);

    $forOther = app(SuggestionCandidates::class)->for($this->other, $this->realm, new SuggestionSample(['Artist'], [['Artist' => 'Delta Moth']]));

    expect(array_column($forOther['collections'], 'id'))->toBe(['collection-private'])
        ->and(array_column($forOther['matches'], 'id'))->toBe(['artist-private']);
});
