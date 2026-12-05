<?php

use App\Enrichment\EnrichmentOntologyFilter;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\RelatedEntity;
use App\Enrichment\SourceResult;
use Illuminate\Support\Facades\Log;

/**
 * A related entity of the filter tests with the given label, type and direction.
 */
function filterEntity(string $label, string $name, string $type, string $direction = RelatedEntity::FROM_RELATED): RelatedEntity
{
    return new RelatedEntity($label, $name, null, ['discogs' => '1'], $type, $direction);
}

/**
 * Filter the entities as related to a Work from Discogs release 249504.
 *
 * @param  list<RelatedEntity>  $related
 * @param  list<string>  $dropped
 */
function filterForWork(array $related, array $dropped = []): SourceResult
{
    return app(EnrichmentOntologyFilter::class)->filter(EnrichmentSource::Discogs, '249504', 'Work', new SourceResult($related, $dropped));
}

beforeEach(function () {
    Log::spy();
});

it('keeps entities whose label and type the ontology allows between the labels', function () {
    $artist = filterEntity('Artist', 'Oasis', 'MADE');
    $label = new RelatedEntity('Organization', 'Creation Records', 'label', ['discogs' => '2294'], 'RELEASED', RelatedEntity::FROM_RELATED);
    $genre = new RelatedEntity('Genre', 'Britpop', null, [], 'HAS_GENRE', RelatedEntity::TO_RELATED);

    $result = filterForWork([$artist, $label, $genre]);

    expect($result->related)->toEqual([$artist, $label, $genre])
        ->and($result->dropped)->toBe([]);

    Log::shouldNotHaveReceived('info');
});

it('drops an unknown type, an unknown label, a type not allowed between the labels and any Person, and logs each', function () {
    $result = filterForWork([
        filterEntity('Artist', 'Owen Morris', 'PRODUCED_BY'),
        filterEntity('Studio', 'Maison Rouge', 'MADE'),
        filterEntity('Organization', 'Creation Records', 'RELEASED', RelatedEntity::TO_RELATED),
        filterEntity('Genre', 'Britpop', 'MADE'),
        filterEntity('Person', 'Noel Gallagher', 'MADE'),
    ]);

    expect($result->related)->toBe([])
        ->and($result->dropped)->toHaveCount(5)
        ->and($result->dropped[0])->toContain('PRODUCED_BY')->toContain('Owen Morris')
        ->and($result->dropped[1])->toContain('Studio')
        ->and($result->dropped[2])->toContain('RELEASED')->toContain('Work')->toContain('Organization')
        ->and($result->dropped[3])->toContain('MADE')->toContain('Genre')
        ->and($result->dropped[4])->toContain('Person');

    Log::shouldHaveReceived('info')->times(5)->withArgs(
        fn (string $message, array $context) => $context['source'] === 'discogs' && $context['external_id'] === '249504' && is_string($context['reason']),
    );
});

it('keeps what the client dropped before its own reasons', function () {
    $result = filterForWork([filterEntity('Artist', 'Owen Morris', 'PRODUCED_BY')], ['label without an id or name']);

    expect($result->dropped)->toHaveCount(2)
        ->and($result->dropped[0])->toBe('label without an id or name');
});

it('maps a synonym to its canonical type', function () {
    config(['ontology.synonyms.DIRECTED' => 'MADE']);

    $result = filterForWork([new RelatedEntity('Artist', 'David Fincher', 'director', ['tmdb' => 'person/7467'], 'directed', RelatedEntity::FROM_RELATED)]);

    expect($result->related)->toHaveCount(1)
        ->and($result->related[0]->relationshipType)->toBe('MADE')
        ->and($result->related[0]->name)->toBe('David Fincher')
        ->and($result->related[0]->kind)->toBe('director')
        ->and($result->related[0]->externalIds)->toBe(['tmdb' => 'person/7467']);
});

it('drops everything for an enriched Person', function () {
    $result = app(EnrichmentOntologyFilter::class)->filter(EnrichmentSource::Discogs, '1', 'Person', new SourceResult([
        new RelatedEntity('Work', 'Definitely Maybe', null, ['discogs' => '249504'], 'MADE', RelatedEntity::TO_RELATED),
    ]));

    expect($result->related)->toBe([])
        ->and($result->dropped[0])->toContain('Person');
});
