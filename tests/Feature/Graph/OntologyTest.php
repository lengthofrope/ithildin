<?php

use App\Graph\Ontology;
use App\Graph\UnknownOntologyType;

/**
 * Replace the ontology config with the fixture file.
 */
function useOntologyFixture(): void
{
    config()->set('ontology', require base_path('tests/Fixtures/ontology.php'));
}

it('holds the ten labels of the briefing', function () {
    expect((new Ontology())->labels())->toEqualCanonicalizing([
        'Person', 'Work', 'Artist', 'Activity', 'Collection', 'Place', 'Event', 'Organization', 'Genre', 'Note',
    ]);
});

it('holds the briefing relationship types plus MENTIONED_IN', function () {
    $types = (new Ontology())->relationshipTypes();

    expect($types)->toHaveCount(19)
        ->and($types)->toContain('LIKES', 'PARTNER_OF', 'SIBLING_OF', 'SAME_AS', 'MENTIONED_IN');
});

it('exposes the naming property of a label', function () {
    $ontology = new Ontology();

    expect($ontology->namingProperty('Person'))->toBe('name')
        ->and($ontology->namingProperty('Work'))->toBe('title');
});

it('resolves synonyms case-insensitively to the canonical type', function (string $given, string $canonical) {
    expect((new Ontology())->canonicalRelationship($given))->toBe($canonical);
})->with([
    ['ENJOYS', 'LIKES'],
    ['loves', 'LIKES'],
    ['HATES', 'DISLIKES'],
    ['LISTENED_TO', 'LISTENS_TO'],
    ['saw', 'WATCHED'],
    ['MARRIED_TO', 'PARTNER_OF'],
    ['likes', 'LIKES'],
]);

it('rejects an unknown relationship type naming it', function () {
    (new Ontology())->canonicalRelationship('FROBNICATES');
})->throws(UnknownOntologyType::class, 'FROBNICATES');

it('rejects an unknown label naming it', function () {
    (new Ontology())->assertLabel('Spaceship');
})->throws(UnknownOntologyType::class, 'Spaceship');

it('accepts a known label', function () {
    (new Ontology())->assertLabel('Person');

    expect(true)->toBeTrue();
});

it('rejects an unknown property naming it and its label', function () {
    (new Ontology())->assertProperties('Person', ['name' => 'Bas', 'shoe_size' => 43]);
})->throws(UnknownOntologyType::class, 'shoe_size');

it('accepts known properties', function () {
    (new Ontology())->assertProperties('Work', ['title' => 'Dummy', 'kind' => 'album', 'year' => 1994]);

    expect(true)->toBeTrue();
});

it('accepts an allowed relationship and returns its canonical type', function () {
    expect((new Ontology())->assertRelationship('ENJOYS', 'Person', 'Work'))->toBe('LIKES');
});

it('rejects a relationship between labels it does not allow', function () {
    (new Ontology())->assertRelationship('PARENT_OF', 'Person', 'Work');
})->throws(UnknownOntologyType::class, 'PARENT_OF');

it('rejects an unknown relationship in assertRelationship', function () {
    (new Ontology())->assertRelationship('FROBNICATES', 'Person', 'Work');
})->throws(UnknownOntologyType::class, 'FROBNICATES');

it('follows a replaced ontology config', function () {
    useOntologyFixture();
    $ontology = new Ontology();

    expect($ontology->labels())->toBe(['Person', 'Pet'])
        ->and($ontology->assertRelationship('OWNS', 'Person', 'Pet'))->toBe('OWNS')
        ->and($ontology->canonicalRelationship('adores'))->toBe('LIKES');

    $ontology->assertLabel('Pet');
});

it('rejects a briefing type left out of the fixture', function () {
    useOntologyFixture();
    $ontology = new Ontology();

    expect(fn () => $ontology->assertLabel('Work'))->toThrow(UnknownOntologyType::class, 'Work')
        ->and(fn () => $ontology->canonicalRelationship('ENJOYS'))->toThrow(UnknownOntologyType::class, 'ENJOYS');
});

it('exposes the endpoints of a relationship type', function () {
    expect((new Ontology())->endpoints('OWNS'))->toBe(['from' => ['Person'], 'to' => ['Work', 'Collection']]);
});

it('exposes the endpoints of the canonical type for a synonym', function () {
    expect((new Ontology())->endpoints('is_fan_of'))->toBe((new Ontology())->endpoints('LIKES'));
});

it('rejects the endpoints of an unknown relationship type', function () {
    (new Ontology())->endpoints('COLLECTS');
})->throws(UnknownOntologyType::class, 'COLLECTS');

it('marks LIVES_IN and PARTNER_OF as single, one open fact at a time', function () {
    $ontology = new Ontology();

    expect($ontology->isSingle('LIVES_IN'))->toBeTrue()
        ->and($ontology->isSingle('PARTNER_OF'))->toBeTrue()
        ->and($ontology->isSingle('married_to'))->toBeTrue()
        ->and($ontology->isSingle('LIKES'))->toBeFalse()
        ->and($ontology->isSingle('SIBLING_OF'))->toBeFalse();
});

it('treats a relationship type without the single flag as not single', function () {
    config()->set('ontology.relationships.COLLECTS', ['from' => ['Person'], 'to' => ['Work']]);

    expect((new Ontology())->isSingle('COLLECTS'))->toBeFalse();
});

it('rejects the single flag of an unknown relationship type', function () {
    (new Ontology())->isSingle('FROBNICATES');
})->throws(UnknownOntologyType::class, 'FROBNICATES');

it('marks only PARTNER_OF and SIBLING_OF as symmetric, following synonyms', function () {
    $ontology = new Ontology();
    $symmetric = array_values(array_filter($ontology->relationshipTypes(), $ontology->isSymmetric(...)));

    expect($symmetric)->toBe(['PARTNER_OF', 'SIBLING_OF'])
        ->and($ontology->isSymmetric('married_to'))->toBeTrue();
});

it('rejects the symmetric flag of an unknown relationship type', function () {
    (new Ontology())->isSymmetric('FROBNICATES');
})->throws(UnknownOntologyType::class, 'FROBNICATES');
