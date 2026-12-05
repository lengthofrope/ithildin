<?php

use App\Graph\GraphAmendmentKind;
use App\Graph\GraphAmendments;
use App\Graph\GraphRebuilder;
use App\Graph\GraphWriteRefused;
use App\Graph\ManualEntry;
use App\Models\GraphAmendment;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->admin = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $this->realm, RealmRole::RealmAdmin);
    $this->jan = app(ManualEntry::class)->addPerson($this->admin, $this->realm, 'Jan', ['dad'])->payload['nodes'][0]['id'];
});

/**
 * The aliases of the node with the id.
 *
 * @return list<string>
 */
function aliasesOf(string $nodeId): array
{
    return test()->graph()->run('MATCH (n {id: $id}) RETURN n.aliases AS a', ['id' => $nodeId])->first()->get('a')?->toArray() ?? [];
}

it('records an alias amendment and adds only the names the node does not carry yet', function () {
    $amendment = app(GraphAmendments::class)->alias($this->admin, $this->realm, $this->jan, ['Jantje', ' jan ', 'DAD', 'jantje', 'Pa']);

    expect($amendment->kind)->toBe(GraphAmendmentKind::Alias)
        ->and($amendment->node_ids)->toBe([$this->jan])
        ->and($amendment->actor_id)->toBe($this->admin->id)
        ->and($amendment->payload['names'])->toBe(['Jantje', ' jan ', 'DAD', 'jantje', 'Pa'])
        ->and(aliasesOf($this->jan))->toBe(['dad', 'Jantje', 'Pa']);
});

it('refuses an alias for an unknown node and records nothing', function () {
    expect(fn () => app(GraphAmendments::class)->alias($this->admin, $this->realm, 'no-such-node', ['Jantje']))->toThrow(GraphWriteRefused::class);

    expect(GraphAmendment::query()->count())->toBe(0);
});

it('refuses an alias for a node of another realm and records nothing', function () {
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $other, RealmRole::RealmAdmin);
    $piet = app(ManualEntry::class)->addPerson($this->admin, $other, 'Piet')->payload['nodes'][0]['id'];

    expect(fn () => app(GraphAmendments::class)->alias($this->admin, $this->realm, $piet, ['Pietje']))->toThrow(GraphWriteRefused::class);

    expect(GraphAmendment::query()->count())->toBe(0)
        ->and(aliasesOf($piet))->toBe([]);
});

it('adds the aliases again in a rebuild', function () {
    app(GraphAmendments::class)->alias($this->admin, $this->realm, $this->jan, ['Jantje']);

    $counts = app(GraphRebuilder::class)->rebuild($this->realm);

    expect(aliasesOf($this->jan))->toBe(['dad', 'Jantje'])
        ->and($counts['amendments'])->toBe(1);
});
