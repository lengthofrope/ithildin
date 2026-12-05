<?php

use App\Eval\EvalFixtureLoader;
use App\Eval\EvalQuestions;
use App\Models\ImportBatch;
use App\Models\Note;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Storage::fake('local');
    $this->owner = User::factory()->globalAdmin()->create();
    $this->loader = app(EvalFixtureLoader::class);
});

/**
 * The names of the nodes with the label in the realm, sorted.
 *
 * @return list<string>
 */
function evalGraphNames(string $label, int $realmId): array
{
    $names = [];

    foreach (test()->graph()->run("MATCH (n:{$label} {realm_id: \$realm}) RETURN coalesce(n.name, n.title) AS name", ['realm' => $realmId]) as $row) {
        $names[] = $row->get('name');
    }

    sort($names);

    return $names;
}

/**
 * The number of nodes and relationships in the realm.
 *
 * @return array{nodes: int, edges: int}
 */
function evalGraphCounts(int $realmId): array
{
    $row = test()->graph()->run('MATCH (n {realm_id: $realm}) OPTIONAL MATCH (n)-[r]->() RETURN count(DISTINCT n) AS nodes, count(r) AS edges', ['realm' => $realmId])->first();

    return ['nodes' => $row->get('nodes'), 'edges' => $row->get('edges')];
}

it('loads the collection through the import pipeline, auto-approved', function () {
    $realm = $this->loader->load($this->owner);

    $this->loader->loadGraph($this->owner, $realm);

    $batch = ImportBatch::where('realm_id', $realm->id)->sole();

    expect($batch->status->value)->toBe('done')
        ->and($batch->preset->name)->toBe('Eval Discogs')
        ->and(evalGraphNames('Work', $realm->id))->toContain('Geogaddi', "Moanin'", 'Isles')
        ->and(evalGraphNames('Collection', $realm->id))->toBe(['Vinyl collection'])
        ->and(evalGraphNames('Genre', $realm->id))->toContain('Ambient', 'Electronic', 'Jazz');
});

it('loads people, relations and likes by hand, reusing the nodes the import made', function () {
    $realm = $this->loader->load($this->owner);

    $this->loader->loadGraph($this->owner, $realm);

    expect(evalGraphNames('Person', $realm->id))->toBe(['Daan', 'Ilse', 'Jan', 'Joris', 'Mara', 'Me', 'Pieter', 'Wout'])
        ->and(evalGraphNames('Artist', $realm->id))->toContain('Bonobo', 'Bicep')
        ->and(array_count_values(evalGraphNames('Artist', $realm->id))['Bonobo'])->toBe(1)
        ->and(evalGraphNames('Collection', $realm->id))->toBe(['Vinyl collection'])
        ->and(Note::where('realm_id', $realm->id)->where('origin', 'manual')->count())->toBeGreaterThan(0);
});

it('is idempotent on a second run', function () {
    $realm = $this->loader->load($this->owner);
    $this->loader->loadGraph($this->owner, $realm);
    $before = evalGraphCounts($realm->id);
    $notes = Note::where('realm_id', $realm->id)->count();

    $this->loader->loadGraph($this->owner, $realm);

    expect(evalGraphCounts($realm->id))->toBe($before)
        ->and(Note::where('realm_id', $realm->id)->count())->toBe($notes)
        ->and(ImportBatch::where('realm_id', $realm->id)->count())->toBe(1);
});

it('refuses a user who is not a global admin', function () {
    $realm = $this->loader->load($this->owner);

    expect(fn () => $this->loader->loadGraph(User::factory()->create(), $realm))->toThrow(AuthorizationException::class);
});

it('expects graph nodes for every collection, path and shared taste question, all present in the fixtures', function () {
    $realm = $this->loader->load($this->owner);
    $this->loader->loadGraph($this->owner, $realm);

    $graphTypes = ['collection', 'path', 'shared_taste'];
    $checked = 0;

    foreach (app(EvalQuestions::class)->all() as $question) {
        if (! in_array($question['type'], $graphTypes, true)) {
            expect($question)->not->toHaveKey('expected_nodes');

            continue;
        }

        expect($question['expected_nodes'] ?? [])->not->toBeEmpty("{$question['id']} has no expected nodes");

        foreach ($question['expected_nodes'] as $node) {
            expect(evalGraphNames($node['label'], $realm->id))->toContain($node['name']);
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThan(10);
});

it('loads the note fixture again after the graph fixtures added their manual notes', function () {
    $realm = $this->loader->load($this->owner);
    $this->loader->loadGraph($this->owner, $realm);

    expect($this->loader->load($this->owner)->id)->toBe($realm->id);
});
