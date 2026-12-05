<?php

use App\Graph\OntologyAdditions;

$entities = ['Person', 'Work', 'Artist', 'Activity', 'Collection', 'Place', 'Event', 'Organization', 'Genre'];

return OntologyAdditions::merge([
    'labels' => [
        'Person' => ['naming_property' => 'name', 'properties' => ['name', 'aliases', 'birth_year']],
        'Work' => ['naming_property' => 'title', 'properties' => ['title', 'aliases', 'kind', 'year', 'external_ids']],
        'Artist' => ['naming_property' => 'name', 'properties' => ['name', 'aliases', 'kind', 'external_ids']],
        'Activity' => ['naming_property' => 'name', 'properties' => ['name', 'aliases']],
        'Collection' => ['naming_property' => 'name', 'properties' => ['name', 'aliases', 'owner']],
        'Place' => ['naming_property' => 'name', 'properties' => ['name', 'aliases', 'country']],
        'Event' => ['naming_property' => 'name', 'properties' => ['name', 'aliases', 'date']],
        'Organization' => ['naming_property' => 'name', 'properties' => ['name', 'aliases', 'kind', 'external_ids']],
        'Genre' => ['naming_property' => 'name', 'properties' => ['name', 'aliases']],
        'Note' => ['naming_property' => 'text', 'properties' => ['text', 'created_at', 'embedding']],
    ],

    'relationships' => [
        'LIKES' => ['from' => ['Person'], 'to' => ['Work', 'Artist', 'Activity', 'Place', 'Organization', 'Genre', 'Collection', 'Event']],
        'DISLIKES' => ['from' => ['Person'], 'to' => ['Work', 'Artist', 'Activity', 'Place', 'Organization', 'Genre', 'Collection', 'Event']],
        'OWNS' => ['from' => ['Person'], 'to' => ['Work', 'Collection']],
        'WATCHED' => ['from' => ['Person'], 'to' => ['Work', 'Event']],
        'LISTENS_TO' => ['from' => ['Person'], 'to' => ['Work', 'Artist', 'Genre']],
        'PLAYS' => ['from' => ['Person'], 'to' => ['Work', 'Activity']],
        'DOES' => ['from' => ['Person'], 'to' => ['Activity']],
        'MADE' => ['from' => ['Artist', 'Person'], 'to' => ['Work']],
        'APPEARS_IN' => ['from' => ['Artist', 'Person'], 'to' => ['Work', 'Event']],
        'RELEASED' => ['from' => ['Organization'], 'to' => ['Work']],
        'PART_OF' => ['from' => ['Work'], 'to' => ['Collection']],
        'HAS_GENRE' => ['from' => ['Work', 'Artist'], 'to' => ['Genre']],
        'WORKS_AT' => ['from' => ['Person'], 'to' => ['Organization']],
        'ATTENDED' => ['from' => ['Person'], 'to' => ['Event']],
        'LIVES_IN' => ['from' => ['Person'], 'to' => ['Place'], 'single' => true],
        'PARENT_OF' => ['from' => ['Person'], 'to' => ['Person']],
        'PARTNER_OF' => ['from' => ['Person'], 'to' => ['Person'], 'single' => true, 'symmetric' => true],
        'SIBLING_OF' => ['from' => ['Person'], 'to' => ['Person'], 'symmetric' => true],
        'SAME_AS' => ['from' => $entities, 'to' => $entities],
        'MENTIONED_IN' => ['from' => $entities, 'to' => ['Note']],
    ],

    'synonyms' => [
        'ENJOYS' => 'LIKES',
        'LOVES' => 'LIKES',
        'IS_FAN_OF' => 'LIKES',
        'HATES' => 'DISLIKES',
        'LISTENED_TO' => 'LISTENS_TO',
        'SAW' => 'WATCHED',
        'MARRIED_TO' => 'PARTNER_OF',
    ],
], __DIR__.'/ontology-additions.json');
