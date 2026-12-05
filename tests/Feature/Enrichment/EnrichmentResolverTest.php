<?php

use App\Enrichment\EnrichmentResolver;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\RelatedEntity;
use App\Imports\EntityMatcher;
use App\Imports\MatchStatus;
use App\Models\Realm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->other = Realm::factory()->create();
});

/**
 * Create a node of the label in the realm with the given properties and no edges.
 *
 * @param  array<string, mixed>  $properties
 */
function resolverNode(int $realmId, string $label, string $id, array $properties): void
{
    test()->graph()->run("CREATE (n:`{$label}`) SET n = \$properties, n.id = \$id, n.realm_id = \$realmId", ['properties' => $properties, 'id' => $id, 'realmId' => $realmId]);
}

/**
 * Resolve the entities in the test realm as Discogs entities.
 *
 * @param  list<RelatedEntity>  $related
 * @return list<array<string, mixed>>
 */
function resolveInRealm(Realm $realm, array $related): array
{
    return app(EnrichmentResolver::class)->resolve($realm, EnrichmentSource::Discogs, $related);
}

it('matches every node of the label in the realm without a user, whatever its edges', function () {
    resolverNode($this->realm->id, 'Artist', 'a-private', ['name' => 'Oasis', 'external_ids' => ['discogs:3040']]);
    test()->graph()->run(
        "MATCH (a {id: 'a-private'}) CREATE (:Person {id: 'p-1', realm_id: \$realmId})-[:LIKES {realm_id: \$realmId, visibility: 'private', author_id: 999, origin: 'user'}]->(a)",
        ['realmId' => $this->realm->id],
    );
    resolverNode($this->realm->id, 'Genre', 'g-bare', ['name' => 'Britpop', 'aliases' => ['Brit-pop']]);

    $matcher = app(EntityMatcher::class);

    expect($matcher->matchInRealm($this->realm, 'Artist', 'Someone Else', ['discogs' => '3040'])->id())->toBe('a-private')
        ->and($matcher->matchInRealm($this->realm, 'Genre', 'brit-pop', [])->id())->toBe('g-bare')
        ->and($matcher->matchInRealm($this->other, 'Genre', 'Britpop', [])->status)->toBe(MatchStatus::New);
});

it('picks the external id first, then a unique name without a conflicting id of the source', function () {
    resolverNode($this->realm->id, 'Organization', 'o-import', ['name' => 'Creation Records Ltd', 'external_ids' => ['discogs:2294']]);
    resolverNode($this->realm->id, 'Artist', 'a-named', ['name' => 'Oasis']);
    resolverNode($this->realm->id, 'Genre', 'g-note', ['name' => 'britpop']);

    $result = resolveInRealm($this->realm, [
        new RelatedEntity('Organization', 'Creation Records', 'label', ['discogs' => '2294'], 'RELEASED', RelatedEntity::FROM_RELATED),
        new RelatedEntity('Artist', 'Oasis', null, ['discogs' => '3040'], 'MADE', RelatedEntity::FROM_RELATED),
        new RelatedEntity('Genre', 'Britpop', null, [], 'HAS_GENRE', RelatedEntity::TO_RELATED),
    ]);

    expect(array_column($result, 'node_id'))->toBe(['o-import', 'a-named', 'g-note'])
        ->and(array_column($result, 'new'))->toBe([false, false, false])
        ->and($result[0])->toMatchArray(['label' => 'Organization', 'name' => 'Creation Records', 'kind' => 'label', 'external_ids' => ['discogs' => '2294'], 'type' => 'RELEASED', 'direction' => 'in']);
});

it('creates a new node when the name clashes or the named node has another id of the source', function () {
    resolverNode($this->realm->id, 'Artist', 'a-other-id', ['name' => 'Oasis', 'external_ids' => ['discogs:9999']]);
    resolverNode($this->realm->id, 'Genre', 'g-1', ['name' => 'Rock']);
    resolverNode($this->realm->id, 'Genre', 'g-2', ['name' => 'rock']);

    $result = resolveInRealm($this->realm, [
        new RelatedEntity('Artist', 'Oasis', null, ['discogs' => '3040'], 'MADE', RelatedEntity::FROM_RELATED),
        new RelatedEntity('Genre', 'Rock', null, [], 'HAS_GENRE', RelatedEntity::TO_RELATED),
    ]);

    expect(array_column($result, 'new'))->toBe([true, true])
        ->and($result[0]['node_id'])->not->toBeIn(['a-other-id'])
        ->and($result[1]['node_id'])->not->toBeIn(['g-1', 'g-2']);
});

it('gives new nodes a deterministic id per realm, label and external id or normalised genre name', function () {
    $entities = [
        new RelatedEntity('Artist', 'Oasis', null, ['discogs' => '3040'], 'MADE', RelatedEntity::FROM_RELATED),
        new RelatedEntity('Genre', 'Indie Rock', null, [], 'HAS_GENRE', RelatedEntity::TO_RELATED),
    ];
    $renamed = [
        new RelatedEntity('Artist', 'Oasis (2)', null, ['discogs' => '3040'], 'MADE', RelatedEntity::FROM_RELATED),
        new RelatedEntity('Genre', '  indie   ROCK ', null, [], 'HAS_GENRE', RelatedEntity::TO_RELATED),
    ];

    $first = array_column(resolveInRealm($this->realm, $entities), 'node_id');

    expect(array_column(resolveInRealm($this->realm, $renamed), 'node_id'))->toBe($first)
        ->and(array_column(resolveInRealm($this->other, $entities), 'node_id'))->each->not->toBeIn($first)
        ->and($first[0])->not->toBe($first[1]);
});

it('never matches a node of another realm with the same external id or name', function () {
    resolverNode($this->other->id, 'Organization', 'o-elsewhere', ['name' => 'Creation Records', 'external_ids' => ['discogs:2294']]);

    $result = resolveInRealm($this->realm, [
        new RelatedEntity('Organization', 'Creation Records', 'label', ['discogs' => '2294'], 'RELEASED', RelatedEntity::FROM_RELATED),
    ]);

    expect($result[0]['new'])->toBeTrue()
        ->and($result[0]['node_id'])->not->toBe('o-elsewhere');
});
