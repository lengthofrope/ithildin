<?php

use App\Graph\GraphSchema;
use App\Models\RealmMembership;
use App\Querying\AgentPrompt;
use App\Querying\ToolContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../Fixtures/querying/graph.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    $this->scene = queryingContributor();
    queryingWrite($this->scene['note'], ['p-bas' => ['Person', 'Bas de Kort'], 'w-dummy' => ['Work', 'Dummy']], [['OWNS', 'p-bas', 'w-dummy']]);
    $this->context = new ToolContext($this->scene['user'], $this->scene['realm']);
});

/**
 * Link the scene's user to a person node in the scene's realm.
 */
function linkPerson(array $scene, string $nodeId): void
{
    RealmMembership::where('user_id', $scene['user']->id)->where('realm_id', $scene['realm']->id)->update(['person_node_id' => $nodeId]);
}

it('names the person linked to the asking member so that I, me and my resolve to them', function () {
    linkPerson($this->scene, 'p-bas');

    $prompt = app(AgentPrompt::class)->system($this->context);

    expect($prompt)->toContain('asked by "Bas de Kort"')
        ->toContain('p-bas')
        ->toContain('"I", "me", "my" and "mine"');
});

it('names nobody when the member has no linked person', function () {
    expect(app(AgentPrompt::class)->system($this->context))->not->toContain('asked by');
});

it('names nobody when the linked person node is unknown in the realm', function () {
    linkPerson($this->scene, 'p-gone');

    expect(app(AgentPrompt::class)->system($this->context))->not->toContain('asked by')
        ->not->toContain('p-gone');
});
