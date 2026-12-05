<?php

use App\Graph\ManualEntry;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(fn () => $this->withoutVite());

/**
 * A member with the role in the given realm (a fresh one by default), made active.
 */
function peopleMember(RealmRole $role = RealmRole::Contributor, ?Realm $realm = null): User
{
    $user = User::factory()->create();
    $realm ??= Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    return $user->refresh();
}

it('lists the visible people of the active realm with their relations, newest first', function () {
    $user = peopleMember();
    $realm = Realm::find($user->active_realm_id);
    $entry = app(ManualEntry::class);

    $entry->addPerson($user, $realm, 'Oldest');
    $entry->addFact($user, $realm, ['label' => 'Person', 'name' => 'Bas'], 'PARENT_OF', ['label' => 'Person', 'name' => 'Anna']);

    $response = $this->actingAs($user)->get('/graph/people')->assertOk();

    $response->assertSeeInOrder(['Anna', 'Bas', 'Oldest'])
        ->assertSeeText('Parent of Anna')
        ->assertSeeText('Child of Bas');
});

it('hides private people from other members and people of other realms', function () {
    $author = peopleMember();
    $realm = Realm::find($author->active_realm_id);
    $other = peopleMember(RealmRole::ReaderAll, $realm);
    $outsider = peopleMember();
    $entry = app(ManualEntry::class);

    $entry->addPerson($author, $realm, 'Visible Vera');
    $entry->addPerson($author, $realm, 'Secret Sam', visibility: NoteVisibility::Private);
    $entry->addPerson($outsider, Realm::find($outsider->active_realm_id), 'Foreign Fred');

    $this->actingAs($other)->get('/graph/people')->assertSeeText('Visible Vera')->assertDontSeeText('Secret Sam')->assertDontSeeText('Foreign Fred');
    $this->actingAs($author)->get('/graph/people')->assertSeeText('Secret Sam');
});

it('shows the forms to contributors and not to readers', function () {
    $contributor = peopleMember();
    $reader = peopleMember(RealmRole::ReaderAll, Realm::find($contributor->active_realm_id));

    $this->actingAs($contributor)->get('/graph/people')->assertSee('name="aliases"', false)->assertSee('name="other_name"', false)->assertSee('name="subject_label"', false);
    $this->actingAs($reader)->get('/graph/people')->assertOk()->assertDontSee('name="aliases"', false)->assertDontSee('name="subject_label"', false);
});

it('shows People and facts in the navigation', function () {
    $this->actingAs(peopleMember(RealmRole::ReaderOwn))->get('/')->assertSeeText('People and facts');
});

it('adds a person through the form, flashes a status and stores a manual note', function () {
    $user = peopleMember();

    $this->actingAs($user)->post('/graph/people', ['name' => 'Anna', 'aliases' => 'Annie, An', 'birth_year' => 1990, 'visibility' => 'private'])
        ->assertRedirect('/graph/people')
        ->assertSessionHas('status');

    $rows = test()->graph()->run('MATCH (p:Person {name: "Anna"}) RETURN p.aliases AS aliases, p.birth_year AS year')->first();
    expect($rows->get('aliases')->toArray())->toBe(['Annie', 'An'])->and($rows->get('year'))->toBe(1990)
        ->and(Note::sole()->visibility)->toBe(NoteVisibility::Private);
});

it('validates the person form and keeps the values', function () {
    $user = peopleMember();

    $this->actingAs($user)->from('/graph/people')->post('/graph/people', ['name' => '', 'aliases' => 'Annie', 'birth_year' => 'abc'])
        ->assertRedirect('/graph/people')
        ->assertSessionHasErrors(['name', 'birth_year'])
        ->assertSessionHasInput('aliases', 'Annie');

    expect(Note::count())->toBe(0);
});

it('adds a relation between an existing person and a new name', function () {
    $user = peopleMember();
    $realm = Realm::find($user->active_realm_id);
    $bas = app(ManualEntry::class)->addPerson($user, $realm, 'Bas')->payload['nodes'][0]['id'];

    $this->actingAs($user)->post('/graph/relations', ['person_id' => $bas, 'type' => 'PARENT_OF', 'other_name' => 'Anna', 'visibility' => 'shared'])
        ->assertRedirect('/graph/people')->assertSessionHas('status');

    expect(test()->graph()->run('MATCH (:Person {name: "Bas"})-[:PARENT_OF]->(:Person {name: "Anna"}) RETURN 1 AS x')->count())->toBe(1);
});

it('adds a relation between two existing people', function () {
    $user = peopleMember();
    $realm = Realm::find($user->active_realm_id);
    $bas = app(ManualEntry::class)->addPerson($user, $realm, 'Bas')->payload['nodes'][0]['id'];
    $eva = app(ManualEntry::class)->addPerson($user, $realm, 'Eva')->payload['nodes'][0]['id'];

    $this->actingAs($user)->post('/graph/relations', ['person_id' => $bas, 'type' => 'PARTNER_OF', 'other_person_id' => $eva, 'visibility' => 'shared'])
        ->assertSessionHas('status');

    expect(test()->graph()->run('MATCH (:Person {name: "Bas"})-[:PARTNER_OF]->(:Person {name: "Eva"}) RETURN 1 AS x')->count())->toBe(1);
});

it('refuses a relation without a second person, with another type or with a person that is not visible', function (array $data, string $field) {
    $user = peopleMember();
    $realm = Realm::find($user->active_realm_id);
    $outsider = peopleMember();
    $foreign = app(ManualEntry::class)->addPerson($outsider, Realm::find($outsider->active_realm_id), 'Eve')->payload['nodes'][0]['id'];
    $bas = app(ManualEntry::class)->addPerson($user, $realm, 'Bas')->payload['nodes'][0]['id'];
    $data = array_map(fn ($value) => $value === '{bas}' ? $bas : ($value === '{foreign}' ? $foreign : $value), $data);

    $this->actingAs($user)->from('/graph/people')->post('/graph/relations', $data)
        ->assertRedirect('/graph/people')->assertSessionHasErrors($field);

    expect(Note::where('realm_id', $realm->id)->count())->toBe(1);
})->with([
    'no second person' => [['person_id' => '{bas}', 'type' => 'PARENT_OF'], 'other_name'],
    'other type' => [['person_id' => '{bas}', 'type' => 'LIKES', 'other_name' => 'X'], 'type'],
    'foreign person' => [['person_id' => '{foreign}', 'type' => 'PARENT_OF', 'other_name' => 'X'], 'person_id'],
]);

it('adds a generic fact and refuses a pair the ontology does not allow', function () {
    $user = peopleMember();
    $fact = ['subject_label' => 'Person', 'subject_name' => 'Bas', 'type' => 'ENJOYS', 'object_label' => 'Artist', 'object_name' => 'Miles Davis', 'visibility' => 'shared'];

    $this->actingAs($user)->post('/graph/facts', $fact)->assertRedirect('/graph/people')->assertSessionHas('status');
    expect(test()->graph()->run('MATCH (:Person {name: "Bas"})-[:LIKES]->(:Artist {name: "Miles Davis"}) RETURN 1 AS x')->count())->toBe(1);

    $this->actingAs($user)->from('/graph/people')->post('/graph/facts', [...$fact, 'subject_label' => 'Artist'])
        ->assertSessionHasErrors('type');
    $this->actingAs($user)->from('/graph/people')->post('/graph/facts', [...$fact, 'object_label' => 'Spaceship'])
        ->assertSessionHasErrors('object_label');

    expect(Note::count())->toBe(1);
});

it('answers 403 when readers post and stores nothing', function (string $uri, array $data) {
    $contributor = peopleMember();
    $reader = peopleMember(RealmRole::ReaderAll, Realm::find($contributor->active_realm_id));

    $this->actingAs($reader)->post($uri, $data)->assertForbidden();

    expect(Note::count())->toBe(0);
})->with([
    'person' => ['/graph/people', ['name' => 'Anna']],
    'relation' => ['/graph/relations', ['person_id' => 'x', 'type' => 'PARENT_OF', 'other_name' => 'Y']],
    'fact' => ['/graph/facts', ['subject_label' => 'Person', 'subject_name' => 'A', 'type' => 'LIKES', 'object_label' => 'Artist', 'object_name' => 'B']],
]);
