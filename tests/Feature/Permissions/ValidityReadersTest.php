<?php

use App\Extraction\CandidateLookup;
use App\Graph\EdgeWrite;
use App\Graph\GraphSchema;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\GraphWriteRefused;
use App\Graph\ManualEntry;
use App\Graph\Neo4jConnection;
use App\Graph\NodeWrite;
use App\Graph\PeopleDirectory;
use App\Graph\Provenance;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    $this->realm = Realm::factory()->create();
    $this->uploader = User::factory()->create();
    $this->member = User::factory()->create();
    $this->admin = User::factory()->create();
    app(MembershipManager::class)->add($this->uploader, $this->realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($this->member, $this->realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($this->admin, $this->realm, RealmRole::RealmAdmin);
});

/**
 * Write `from TYPE to` from an import row of the uploader, so no note mention keeps the nodes visible, and return its edge id.
 *
 * @param array{0: string, 1: string} $from label and name; the name doubles as id
 * @param array{0: string, 1: string} $to label and name; the name doubles as id
 */
function rowFact(Realm $realm, User $uploader, int $row, array $from, string $type, array $to, ?string $validTo = null): void
{
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $realm->id,
        provenance: new Provenance(
            authorId: $uploader->id,
            visibility: NoteVisibility::Shared,
            importRowId: $row,
            importBatchId: 1,
            validFrom: CarbonImmutable::parse('2010-01-01'),
            validTo: $validTo === null ? null : CarbonImmutable::parse($validTo),
        ),
        nodes: [new NodeWrite($from[0], $from[1], ['name' => $from[1]]), new NodeWrite($to[0], $to[1], ['name' => $to[1]])],
        edges: [new EdgeWrite($type, $from[1], $to[1])],
    ));
}

/**
 * Hide every edge of the type for the user.
 */
function hideEdges(string $type, User $user): void
{
    app(Neo4jConnection::class)->client()->run("MATCH ()-[r:{$type}]->() SET r.hidden_for = \$user", ['user' => $user->id]);
}

/**
 * The relation names per person the viewer sees on People and facts.
 *
 * @return array<string, list<string>>
 */
function relationsSeenBy(User $viewer, Realm $realm): array
{
    return collect(app(PeopleDirectory::class)->people($viewer, $realm))
        ->mapWithKeys(fn (array $person) => [$person['name'] => array_column($person['relations'], 'name')])
        ->sortKeys()
        ->all();
}

it('lists no closed relation and no relation hidden for someone else on People and facts, except to admins', function () {
    rowFact($this->realm, $this->uploader, 1, ['Person', 'Bas'], 'PARTNER_OF', ['Person', 'Eva'], '2015-01-01');
    rowFact($this->realm, $this->uploader, 2, ['Person', 'Bas'], 'SIBLING_OF', ['Person', 'Jan']);
    rowFact($this->realm, $this->uploader, 3, ['Person', 'Bas'], 'LIKES', ['Artist', 'Nova']);
    rowFact($this->realm, $this->uploader, 4, ['Person', 'Eva'], 'LIKES', ['Artist', 'Nova']);
    hideEdges('SIBLING_OF', $this->uploader);

    expect(relationsSeenBy($this->member, $this->realm))->toBe(['Bas' => [], 'Eva' => []])
        ->and(relationsSeenBy($this->uploader, $this->realm))->toBe(['Bas' => ['Jan'], 'Eva' => [], 'Jan' => ['Bas']])
        ->and(relationsSeenBy($this->admin, $this->realm))->toBe(['Bas' => ['Jan'], 'Eva' => [], 'Jan' => ['Bas']]);
});

it('offers no candidate reached only through a closed edge or an edge hidden for someone else', function () {
    rowFact($this->realm, $this->uploader, 1, ['Person', 'Bas'], 'LIKES', ['Artist', 'Nova']);
    rowFact($this->realm, $this->uploader, 2, ['Person', 'Bas'], 'LIKES', ['Artist', 'Oasis'], '2015-01-01');
    rowFact($this->realm, $this->uploader, 3, ['Person', 'Bas'], 'LIKES', ['Artist', 'Portishead']);
    hideEdges('LIKES', $this->uploader);
    app(Neo4jConnection::class)->client()->run("MATCH ()-[r:LIKES]->({id: 'Nova'}) REMOVE r.hidden_for");
    $note = fn (User $author) => Note::factory()->create([
        'realm_id' => $this->realm->id,
        'author_id' => $author->id,
        'text' => 'Bas heard Nova, Oasis and Portishead',
    ]);

    expect(collect(app(CandidateLookup::class)->lookup($note($this->member)))->pluck('id')->sort()->values()->all())
        ->toBe(['Bas', 'Nova'])
        ->and(collect(app(CandidateLookup::class)->lookup($note($this->uploader)))->pluck('id')->sort()->values()->all())
        ->toBe(['Bas', 'Nova', 'Portishead']);
});

it('refuses a manual fact naming a node reached only through a closed or hidden edge', function (string $node) {
    rowFact($this->realm, $this->uploader, 1, ['Person', 'Bas'], 'LIKES', ['Artist', 'Nova']);
    rowFact($this->realm, $this->uploader, 2, ['Person', 'Eva'], 'LIKES', ['Artist', 'Oasis'], '2015-01-01');
    rowFact($this->realm, $this->uploader, 3, ['Person', 'Jan'], 'LIKES', ['Artist', 'Portishead']);
    app(Neo4jConnection::class)->client()->run("MATCH ({id: 'Jan'})-[r:LIKES]->() SET r.hidden_for = \$user", ['user' => $this->uploader->id]);

    app(ManualEntry::class)->addFact($this->member, $this->realm, 'Bas', 'LIKES', $node);
})->with(['closed' => 'Oasis', 'hidden' => 'Portishead'])->throws(GraphWriteRefused::class);
