<?php

use App\Graph\Ontology;
use App\Graph\OntologyAdditionRefused;
use App\Graph\OntologyAdditions;
use App\Graph\UnknownOntologyType;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Return the path of a fresh additions file holding an empty document.
 */
function emptyAdditionsFile(): string
{
    $path = tempnam(sys_get_temp_dir(), 'additions');
    file_put_contents($path, json_encode(['labels' => new stdClass(), 'relationships' => new stdClass()]));

    return $path;
}

it('merges the additions file into the ontology config', function () {
    $base = require base_path('tests/Fixtures/ontology.php');
    config()->set('ontology', OntologyAdditions::merge($base, base_path('tests/Fixtures/ontology-additions.json')));
    $ontology = new Ontology();

    expect($ontology->labels())->toContain('Vehicle')
        ->and($ontology->namingProperty('Vehicle'))->toBe('name')
        ->and($ontology->assertRelationship('DRIVES', 'Person', 'Vehicle'))->toBe('DRIVES')
        ->and($ontology->endpoints('DRIVES'))->toBe(['from' => ['Person'], 'to' => ['Vehicle']]);
});

it('leaves the ontology unchanged when the additions file is missing', function () {
    $base = require base_path('tests/Fixtures/ontology.php');

    expect(OntologyAdditions::merge($base, '/nonexistent/additions.json'))->toBe($base);
});

it('loads the real additions file into config/ontology.php', function () {
    $config = require base_path('config/ontology.php');

    expect($config['labels'])->toHaveKey('Person')
        ->and($config['relationships'])->toHaveKey('LIKES');
});

it('writes a label with its description and reads it back', function () {
    $path = emptyAdditionsFile();
    $additions = new OntologyAdditions($path);

    $additions->add('label', 'Vehicle', 'A thing that moves people');

    $stored = json_decode(file_get_contents($path), true);
    expect($stored['labels']['Vehicle']['description'])->toBe('A thing that moves people')
        ->and($stored['labels']['Vehicle']['naming_property'])->toBe('name')
        ->and($stored['labels']['Vehicle']['approved_at'])->toBeString()
        ->and((new Ontology())->labels())->toContain('Vehicle');
});

it('writes a relationship with its endpoints', function () {
    $path = emptyAdditionsFile();

    (new OntologyAdditions($path))->add('relationship', 'COLLECTS', 'A person collects things', ['Person'], ['Collection']);

    $stored = json_decode(file_get_contents($path), true);
    expect($stored['relationships']['COLLECTS']['from'])->toBe(['Person'])
        ->and((new Ontology())->assertRelationship('COLLECTS', 'Person', 'Collection'))->toBe('COLLECTS');
});

it('keeps earlier additions when adding another', function () {
    $path = emptyAdditionsFile();
    $additions = new OntologyAdditions($path);

    $additions->add('label', 'Vehicle', 'A vehicle');
    $additions->add('label', 'Tool', 'A tool');

    expect(array_keys(json_decode(file_get_contents($path), true)['labels']))->toBe(['Vehicle', 'Tool']);
});

it('refuses a type that already exists', function (string $kind, string $name) {
    $path = emptyAdditionsFile();

    expect(fn () => (new OntologyAdditions($path))->add($kind, $name, 'x', ['Person'], ['Work']))->toThrow(OntologyAdditionRefused::class);
})->with([
    'label' => ['label', 'Person'],
    'relationship' => ['relationship', 'LIKES'],
    'synonym' => ['relationship', 'LOVES'],
]);

it('overwrites an identical approved type instead of refusing it', function () {
    $path = emptyAdditionsFile();
    $additions = new OntologyAdditions($path);
    $additions->add('label', 'Vehicle', 'A vehicle');
    $additions->add('label', 'Vehicle', 'A vehicle');

    expect(array_keys(json_decode(file_get_contents($path), true)['labels']))->toBe(['Vehicle']);
});

it('treats relationship endpoints as sets when re-adding', function () {
    $path = emptyAdditionsFile();
    $additions = new OntologyAdditions($path);
    $additions->add('relationship', 'COLLECTS', 'Collects', ['Person', 'Organization'], ['Work']);
    $additions->add('relationship', 'COLLECTS', 'Collects', ['Organization', 'Person'], ['Work']);

    expect(array_keys(json_decode(file_get_contents($path), true)['relationships']))->toBe(['COLLECTS']);
});

it('refuses a re-added approved type with other endpoints or of the other kind', function (callable $second) {
    $path = emptyAdditionsFile();
    $additions = new OntologyAdditions($path);
    $additions->add('relationship', 'COLLECTS', 'Collects', ['Person'], ['Work']);

    expect(fn () => $second($additions))->toThrow(OntologyAdditionRefused::class);
})->with([
    'other endpoints' => [fn (OntologyAdditions $a) => $a->add('relationship', 'COLLECTS', 'Collects', ['Person'], ['Organization'])],
    'other kind' => [fn (OntologyAdditions $a) => $a->add('label', 'COLLECTS', 'Collects')],
]);

it('refuses an approved label re-added as a relationship', function () {
    $additions = new OntologyAdditions(emptyAdditionsFile());
    $additions->add('label', 'VEHICLE', 'A vehicle');

    expect(fn () => $additions->add('relationship', 'VEHICLE', 'x', ['Person'], ['Work']))->toThrow(OntologyAdditionRefused::class);
});

it('refuses names in the wrong case', function (string $kind, string $name) {
    expect(fn () => (new OntologyAdditions(emptyAdditionsFile()))->add($kind, $name, 'x', ['Person'], ['Work']))->toThrow(OntologyAdditionRefused::class);
})->with([
    'label in snake case' => ['label', 'my_label'],
    'label lowercase' => ['label', 'vehicle'],
    'label with space' => ['label', 'My Label'],
    'relationship in pascal case' => ['relationship', 'Collects'],
    'relationship with space' => ['relationship', 'COLLECTS THINGS'],
    'relationship with trailing underscore' => ['relationship', 'COLLECTS_'],
]);

it('refuses a relationship without known endpoints', function (array $from, array $to) {
    expect(fn () => (new OntologyAdditions(emptyAdditionsFile()))->add('relationship', 'COLLECTS', 'x', $from, $to))->toThrow(OntologyAdditionRefused::class);
})->with([
    'no from' => [[], ['Work']],
    'no to' => [['Person'], []],
    'unknown label' => [['Person'], ['Spaceship']],
]);

it('refuses an empty description and an unknown kind', function () {
    $additions = new OntologyAdditions(emptyAdditionsFile());

    expect(fn () => $additions->add('label', 'Vehicle', '  '))->toThrow(OntologyAdditionRefused::class)
        ->and(fn () => $additions->add('node', 'Vehicle', 'x'))->toThrow(OntologyAdditionRefused::class);
});

it('leaves no temporary file and keeps the old content when a write is refused', function () {
    $path = emptyAdditionsFile();
    $before = file_get_contents($path);

    try {
        (new OntologyAdditions($path))->add('label', 'bad name', 'x');
    } catch (OntologyAdditionRefused) {
    }

    expect(file_get_contents($path))->toBe($before)
        ->and(glob(dirname($path).'/'.basename($path).'.*'))->toBe([]);
});

it('does not make unknown types known', function () {
    expect(fn () => (new Ontology())->canonicalRelationship('NEVER_ADDED'))->toThrow(UnknownOntologyType::class);
});

it('holds the additions lock while writing, so a concurrent addition waits instead of overwriting', function () {
    $path = emptyAdditionsFile();
    $lock = Cache::lock('ontology-additions', 30);
    $lock->get();

    try {
        expect(fn () => (new OntologyAdditions($path))->add('label', 'Pet', 'A pet animal'))->toThrow(LockTimeoutException::class);
        expect(json_decode(file_get_contents($path), true)['labels'])->toBe([]);
    } finally {
        $lock->release();
    }

    (new OntologyAdditions($path))->add('label', 'Pet', 'A pet animal');
    expect(json_decode(file_get_contents($path), true)['labels'])->toHaveKey('Pet');

    unlink($path);
});
