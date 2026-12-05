<?php

return [
    'labels' => [
        'Person' => ['naming_property' => 'name', 'properties' => ['name', 'aliases']],
        'Pet' => ['naming_property' => 'name', 'properties' => ['name', 'species']],
    ],
    'relationships' => [
        'LIKES' => ['from' => ['Person'], 'to' => ['Pet']],
        'OWNS' => ['from' => ['Person'], 'to' => ['Pet']],
    ],
    'synonyms' => [
        'ADORES' => 'LIKES',
    ],
];
