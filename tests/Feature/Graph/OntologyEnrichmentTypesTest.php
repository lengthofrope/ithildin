<?php

use App\Graph\Ontology;
use App\Graph\UnknownOntologyType;

it('lets an Organization carry external ids', function () {
    (new Ontology())->assertProperties('Organization', ['name' => 'Warp', 'external_ids' => ['discogs:23528']]);

    expect(true)->toBeTrue();
});

it('has RELEASED from Organization to Work as a core type', function () {
    expect((new Ontology())->assertRelationship('RELEASED', 'Organization', 'Work'))->toBe('RELEASED');
});

it('refuses RELEASED from Work to Organization', function () {
    (new Ontology())->assertRelationship('RELEASED', 'Work', 'Organization');
})->throws(UnknownOntologyType::class);
