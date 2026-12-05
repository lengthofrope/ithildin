<?php

use App\Graph\GraphAmendments;
use App\Graph\ManualEntry;
use App\Graph\NodeMerge;
use App\Graph\PersonFacts;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Permissions\Validity;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * A member with the role in the realm.
 */
function factsMember(Realm $realm, RealmRole $role = RealmRole::Contributor): User
{
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    return $user->refresh();
}

/**
 * The id of the node the fact write created or reused for the name.
 */
function nodeIdByName(string $name): string
{
    return test()->graph()->run('MATCH (n {name: $name}) RETURN n.id AS id', ['name' => $name])->first()->get('id');
}

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->author = factsMember($this->realm);
    $this->entry = app(ManualEntry::class);
    $this->entry->addFact($this->author, $this->realm, ['label' => 'Person', 'name' => 'Bas'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    $this->bas = nodeIdByName('Bas');
});

it('returns the visible facts of a person with relation, other end, source and validity', function () {
    $page = app(PersonFacts::class)->for($this->author, $this->realm, $this->bas, Validity::now());

    expect($page['person']['name'])->toBe('Bas')
        ->and($page['facts'])->toHaveCount(1)
        ->and($page['facts'][0])->toMatchArray(['type' => 'LIVES_IN', 'outgoing' => true, 'other_name' => 'Utrecht', 'closed' => false, 'valid_to' => null])
        ->and($page['facts'][0]['source_note_id'])->not->toBeNull()
        ->and($page['facts'][0]['valid_from'])->not->toBeNull();
});

it('returns null for a person the user may not see', function () {
    $this->entry->addPerson($this->author, $this->realm, 'Secret Sam', visibility: NoteVisibility::Private);
    $other = factsMember($this->realm, RealmRole::ReaderAll);
    $outsider = factsMember(Realm::factory()->create());

    expect(app(PersonFacts::class)->for($other, $this->realm, nodeIdByName('Secret Sam'), Validity::now()))->toBeNull()
        ->and(app(PersonFacts::class)->for($outsider, $this->realm, $this->bas, Validity::now()))->toBeNull();
});

it('hides private facts from other members', function () {
    $this->entry->addFact($this->author, $this->realm, $this->bas, 'PARTNER_OF', ['label' => 'Person', 'name' => 'Private Pat'], NoteVisibility::Private);
    $other = factsMember($this->realm, RealmRole::ReaderAll);

    expect(app(PersonFacts::class)->for($other, $this->realm, $this->bas, Validity::now())['facts'])->toHaveCount(1)
        ->and(app(PersonFacts::class)->for($this->author, $this->realm, $this->bas, Validity::now())['facts'])->toHaveCount(2);
});

it('shows a closed fact only for a date before it closed and marks it closed', function () {
    $edgeId = $this->graph()->run('MATCH ()-[r:LIVES_IN]->() RETURN r.id AS id')->first()->get('id');
    app(GraphAmendments::class)->close($this->author, $this->realm, $edgeId, CarbonImmutable::now()->addMinute());
    $service = app(PersonFacts::class);

    $before = $service->for($this->author, $this->realm, $this->bas, Validity::at(CarbonImmutable::now()->addSeconds(30)));
    $after = $service->for($this->author, $this->realm, $this->bas, Validity::at(CarbonImmutable::now()->addDay()));

    expect($before['facts'])->toHaveCount(1)
        ->and($before['facts'][0]['closed'])->toBeTrue()
        ->and($before['facts'][0]['valid_to'])->not->toBeNull()
        ->and($after['facts'])->toBe([]);
});

it('keeps the person reachable when all their facts are closed', function () {
    $edgeId = $this->graph()->run('MATCH ()-[r:LIVES_IN]->() RETURN r.id AS id')->first()->get('id');
    app(GraphAmendments::class)->close($this->author, $this->realm, $edgeId, CarbonImmutable::now()->addSecond());

    $page = app(PersonFacts::class)->for($this->author, $this->realm, $this->bas, Validity::at(CarbonImmutable::now()->addDay()));

    expect($page)->not->toBeNull()->and($page['facts'])->toBe([]);
});

it('lets a member correct or hide only facts about their linked person', function () {
    $this->entry->addFact($this->author, $this->realm, ['label' => 'Person', 'name' => 'Ann'], 'PARTNER_OF', ['label' => 'Person', 'name' => 'Ben']);
    $member = factsMember($this->realm);
    RealmMembership::where('user_id', $member->id)->where('realm_id', $this->realm->id)->update(['person_node_id' => $this->bas]);
    $service = app(PersonFacts::class);

    $own = $service->for($member, $this->realm, $this->bas, Validity::now())['facts'][0];
    $foreign = $service->for($member, $this->realm, nodeIdByName('Ann'), Validity::now())['facts'][0];

    expect($own['may_correct'])->toBeTrue()->and($own['may_hide'])->toBeTrue()
        ->and($foreign['may_correct'])->toBeFalse()->and($foreign['may_hide'])->toBeFalse();
});

it('leaves out a self-loop left by merging two people who shared a closed edge', function () {
    $this->entry->addFact($this->author, $this->realm, ['label' => 'Person', 'name' => 'Eva'], 'PARENT_OF', ['label' => 'Person', 'name' => 'Jantje']);
    $eva = nodeIdByName('Eva');
    $jantje = nodeIdByName('Jantje');
    $edgeId = $this->graph()->run('MATCH ()-[r:PARENT_OF]->() RETURN r.id AS id')->first()->get('id');
    $admin = factsMember($this->realm, RealmRole::RealmAdmin);
    app(GraphAmendments::class)->close($admin, $this->realm, $edgeId, CarbonImmutable::now()->addYear());
    app(NodeMerge::class)->merge($admin, $this->realm, $eva, $jantje);

    $page = app(PersonFacts::class)->for($this->author, $this->realm, $eva, Validity::now());

    expect($this->graph()->run('MATCH (n {id: $id})-[r:PARENT_OF]->(n) RETURN count(r) AS c', ['id' => $eva])->first()->get('c'))->toBe(1)
        ->and($page['facts'])->toBe([]);
});

it('shows the title of a Work at the other end of a fact', function () {
    $this->entry->addFact($this->author, $this->realm, $this->bas, 'OWNS', ['label' => 'Work', 'name' => 'Kind of Blue']);

    $facts = app(PersonFacts::class)->for($this->author, $this->realm, $this->bas, Validity::now())['facts'];
    $owned = collect($facts)->firstWhere('type', 'OWNS');

    expect($owned['other_name'])->toBe('Kind of Blue')
        ->and($owned['other_label'])->toBe('Work');
});
