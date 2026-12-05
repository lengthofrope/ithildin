<?php

use App\Graph\ContradictionFinder;
use App\Graph\GraphAmendments;
use App\Graph\ManualEntry;
use App\Graph\UnknownOntologyType;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * A member with the role in the realm.
 */
function contradictionMember(Realm $realm, RealmRole $role = RealmRole::Contributor): User
{
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    return $user->refresh();
}

/**
 * The id of the node with the name.
 */
function contradictionNodeId(string $name): string
{
    return test()->graph()->run('MATCH (n) WHERE n.name = $name RETURN n.id AS id', ['name' => $name])->first()->get('id');
}

/**
 * The id of the only edge of the type.
 */
function contradictionEdgeId(string $type): string
{
    return test()->graph()->run("MATCH ()-[r:{$type}]->() RETURN r.id AS id")->first()->get('id');
}

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->author = contradictionMember($this->realm);
    $this->entry = app(ManualEntry::class);
    $this->entry->addFact($this->author, $this->realm, ['label' => 'Person', 'name' => 'Bas'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    $this->bas = contradictionNodeId('Bas');
    $this->entry->addFact($this->author, $this->realm, $this->bas, 'LIKES', ['label' => 'Genre', 'name' => 'Jazz']);
    $this->entry->addFact($this->author, $this->realm, $this->bas, 'PARTNER_OF', ['label' => 'Person', 'name' => 'Eva']);
    $this->finder = app(ContradictionFinder::class);
    $this->later = CarbonImmutable::now()->addMinute();
});

it('returns the open edge of a single type that a new target replaces, with a description', function () {
    $closes = $this->finder->closes($this->author, $this->realm, 'LIVES_IN', $this->bas, 'some-new-place', false, $this->later);

    expect($closes)->toHaveCount(1)
        ->and($closes[0]['id'])->toBe(contradictionEdgeId('LIVES_IN'))
        ->and($closes[0]['description'])->toStartWith('Bas LIVES_IN Utrecht');
});

it('returns nothing for a single type with the same target', function () {
    expect($this->finder->closes($this->author, $this->realm, 'LIVES_IN', $this->bas, contradictionNodeId('Utrecht'), false, $this->later))->toBe([]);
});

it('treats a synonym of a single type as that type', function () {
    $closes = $this->finder->closes($this->author, $this->realm, 'married_to', $this->bas, 'someone-new', false, $this->later);

    expect(array_column($closes, 'id'))->toBe([contradictionEdgeId('PARTNER_OF')]);
});

it('returns nothing for a new target of a type that is not single', function () {
    expect($this->finder->closes($this->author, $this->realm, 'LIKES', $this->bas, 'another-genre', false, $this->later))->toBe([]);
});

it('returns the open edge with the same type, start and end for an ended fact', function () {
    $closes = $this->finder->closes($this->author, $this->realm, 'LIKES', $this->bas, contradictionNodeId('Jazz'), true, $this->later);

    expect(array_column($closes, 'id'))->toBe([contradictionEdgeId('LIKES')])
        ->and($closes[0]['description'])->toStartWith('Bas LIKES Jazz');
});

it('returns only the edge to the named end for an ended fact of a single type', function () {
    expect($this->finder->closes($this->author, $this->realm, 'LIVES_IN', $this->bas, 'some-new-place', true, $this->later))->toBe([])
        ->and(array_column($this->finder->closes($this->author, $this->realm, 'LIVES_IN', $this->bas, contradictionNodeId('Utrecht'), true, $this->later), 'id'))->toBe([contradictionEdgeId('LIVES_IN')]);
});

it('leaves out an edge that is already closed', function () {
    app(GraphAmendments::class)->close($this->author, $this->realm, contradictionEdgeId('LIVES_IN'), CarbonImmutable::now()->addSecond());

    expect($this->finder->closes($this->author, $this->realm, 'LIVES_IN', $this->bas, 'some-new-place', false, $this->later))->toBe([]);
});

it('leaves out an edge that starts at or after the moment the new fact starts', function () {
    expect($this->finder->closes($this->author, $this->realm, 'LIVES_IN', $this->bas, 'some-new-place', false, CarbonImmutable::now()->subYear()))->toBe([]);
});

it('leaves out an edge the user may not see', function () {
    $this->entry->addFact($this->author, $this->realm, ['label' => 'Person', 'name' => 'Dirk'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Delft'], NoteVisibility::Private);
    $dirk = contradictionNodeId('Dirk');
    $reader = contradictionMember($this->realm, RealmRole::ReaderAll);
    $outsider = contradictionMember(Realm::factory()->create(), RealmRole::RealmAdmin);

    expect($this->finder->closes($reader, $this->realm, 'LIVES_IN', $dirk, 'some-new-place', false, $this->later))->toBe([])
        ->and($this->finder->closes($this->author, $this->realm, 'LIVES_IN', $dirk, 'some-new-place', false, $this->later))->toHaveCount(1)
        ->and($this->finder->closes($outsider, $this->realm, 'LIVES_IN', $this->bas, 'some-new-place', false, $this->later))->toBe([]);
});

it('leaves out an edge of another realm', function () {
    $other = Realm::factory()->create();
    $otherAuthor = contradictionMember($other);
    $this->entry->addFact($otherAuthor, $other, ['label' => 'Person', 'name' => 'Olaf'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Oslo']);

    expect($this->finder->closes($this->author, $this->realm, 'LIVES_IN', contradictionNodeId('Olaf'), 'some-new-place', false, $this->later))->toBe([]);
});

it('leaves out an edge hidden for another member', function () {
    $this->graph()->run('MATCH ()-[r:LIVES_IN]->() SET r.hidden_for = $uid', ['uid' => $this->author->id + 1000]);

    expect($this->finder->closes($this->author, $this->realm, 'LIVES_IN', $this->bas, 'some-new-place', false, $this->later))->toBe([]);
});

it('closes a reversed partner edge when the partnership ends', function () {
    $closes = $this->finder->closes($this->author, $this->realm, 'PARTNER_OF', contradictionNodeId('Eva'), $this->bas, true, $this->later);

    expect(array_column($closes, 'id'))->toBe([contradictionEdgeId('PARTNER_OF')])
        ->and($closes[0]['description'])->toStartWith('Bas PARTNER_OF Eva');
});

it('closes a reversed partner edge when the end of that edge gets a new partner', function () {
    $closes = $this->finder->closes($this->author, $this->realm, 'PARTNER_OF', contradictionNodeId('Eva'), 'someone-new', false, $this->later);

    expect(array_column($closes, 'id'))->toBe([contradictionEdgeId('PARTNER_OF')]);
});

it('closes the open partner edges of both proposed partners, in either direction', function () {
    $this->entry->addFact($this->author, $this->realm, ['label' => 'Person', 'name' => 'Fenna'], 'PARTNER_OF', ['label' => 'Person', 'name' => 'Dirk']);
    $fennaDirk = $this->graph()->run('MATCH (:Person {name: "Fenna"})-[r:PARTNER_OF]->() RETURN r.id AS id')->first()->get('id');
    $basEva = $this->graph()->run('MATCH (:Person {name: "Bas"})-[r:PARTNER_OF]->() RETURN r.id AS id')->first()->get('id');

    $closes = $this->finder->closes($this->author, $this->realm, 'PARTNER_OF', $this->bas, contradictionNodeId('Dirk'), false, $this->later);

    expect(array_column($closes, 'id'))->toEqualCanonicalizing([$basEva, $fennaDirk]);
});

it('keeps the direction of a type that is not symmetric', function () {
    $this->entry->addFact($this->author, $this->realm, ['label' => 'Person', 'name' => 'Jan'], 'PARENT_OF', $this->bas);

    expect($this->finder->closes($this->author, $this->realm, 'PARENT_OF', $this->bas, contradictionNodeId('Jan'), true, $this->later))->toBe([]);
});

it('closes a reversed sibling edge when it ends, but not the edge to another sibling', function () {
    $this->entry->addFact($this->author, $this->realm, $this->bas, 'SIBLING_OF', ['label' => 'Person', 'name' => 'Anna']);
    $this->entry->addFact($this->author, $this->realm, $this->bas, 'SIBLING_OF', ['label' => 'Person', 'name' => 'Kees']);
    $basAnna = $this->graph()->run('MATCH ()-[r:SIBLING_OF]->(:Person {name: "Anna"}) RETURN r.id AS id')->first()->get('id');

    $closes = $this->finder->closes($this->author, $this->realm, 'SIBLING_OF', contradictionNodeId('Anna'), $this->bas, true, $this->later);

    expect(array_column($closes, 'id'))->toBe([$basAnna]);
});

it('refuses an unknown relationship type', function () {
    $this->finder->closes($this->author, $this->realm, 'FROBNICATES', $this->bas, 'x', false, $this->later);
})->throws(UnknownOntologyType::class, 'FROBNICATES');
