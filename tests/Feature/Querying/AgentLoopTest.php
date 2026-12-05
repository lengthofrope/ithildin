<?php

use App\Models\Realm;
use App\Models\User;
use App\Querying\AgentTool;
use App\Querying\AgentTools;
use App\Querying\ToolContext;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../Fixtures/querying/graph.php';
require_once __DIR__.'/../../Fixtures/querying/agent.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->member = User::factory()->create();
    app(MembershipManager::class)->add($this->member, $this->realm, RealmRole::Contributor);
    $this->admin = User::factory()->create(['is_global_admin' => true]);
});

/**
 * The names of the tools offered to the user in the test realm.
 *
 * @return list<string>
 */
function offeredToolNames(User $user, Realm $realm): array
{
    return array_map(fn (AgentTool $tool): string => $tool->name(), app(AgentTools::class)->for(new ToolContext($user, $realm)));
}

it('offers the five filtered tools to a member and adds run_cypher for a global admin', function () {
    $five = ['find_entity', 'get_neighbors', 'shortest_path', 'common_neighbors', 'search_notes'];

    expect(offeredToolNames($this->member, $this->realm))->toBe($five)
        ->and(offeredToolNames($this->admin, $this->realm))->toBe([...$five, 'run_cypher']);
});

it('leaves run_cypher out for a global admin when the realm query model is on an external provider', function (string $location) {
    agentQueryModel($this->realm, $location);

    expect(offeredToolNames($this->admin, $this->realm))->not->toContain('run_cypher');
})->with(['eu', 'us']);

it('offers run_cypher to a global admin when the realm query model is on a local provider', function () {
    agentQueryModel($this->realm, 'local');

    expect(offeredToolNames($this->admin, $this->realm))->toContain('run_cypher');
});
