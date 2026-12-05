<?php

use App\Graph\ManualEntry;
use App\Imports\ImportBatches;
use App\Imports\ImportReview;
use App\Imports\ProposeImportBatch;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
        ->assertSessionHasErrors(['name', 'birth_year'], null, 'addPerson')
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
        ->assertRedirect('/graph/people')->assertSessionHasErrors($field, null, 'addRelation');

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
        ->assertSessionHasErrors('type', null, 'addFact');
    $this->actingAs($user)->from('/graph/people')->post('/graph/facts', [...$fact, 'object_label' => 'Spaceship'])
        ->assertSessionHasErrors('object_label', null, 'addFact');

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

/**
 * Import a CSV of people and the artists they like into the realm as a realm admin, through upload, the propose job and approval.
 */
function peopleImport(string $csv, Realm $realm): void
{
    $admin = User::factory()->create();
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);
    $path = tempnam(sys_get_temp_dir(), 'people');
    file_put_contents($path, $csv);
    $batch = app(ImportBatches::class)->upload($admin, $realm, new UploadedFile($path, 'people.csv', null, null, true), NoteVisibility::Shared);

    ProposeImportBatch::dispatch($batch->id, [
        'columns' => ['Person' => 'Person.name', 'Artist' => 'Artist.name'],
        'edges' => [['type' => 'LIKES', 'from' => 'Person', 'to' => 'Artist']],
    ]);
    app(ImportReview::class)->approve($admin, $batch->fresh());
}

it('lists an imported person, but not one visible only through another member\'s private note or one of another realm', function () {
    Storage::fake('local');
    $viewer = peopleMember(RealmRole::ReaderAll);
    $realm = Realm::find($viewer->active_realm_id);
    $author = peopleMember(RealmRole::Contributor, $realm);
    $otherRealm = Realm::factory()->create();
    app(MembershipManager::class)->add($viewer, $otherRealm, RealmRole::ReaderAll);

    peopleImport("Person,Artist\nImported Iris,Nova\n", $realm);
    peopleImport("Person,Artist\nForeign Fiona,Nova\n", $otherRealm);
    app(ManualEntry::class)->addFact($author, $realm, ['label' => 'Person', 'name' => 'Hidden Hank'], 'LIKES', ['label' => 'Artist', 'name' => 'Delta Moth'], NoteVisibility::Private);

    $this->actingAs($viewer)->get('/graph/people')->assertOk()
        ->assertSeeText('Imported Iris')
        ->assertDontSeeText('Hidden Hank')
        ->assertDontSeeText('Foreign Fiona');
});

it('answers a relation from a node the ontology does not allow with a form error instead of a server error', function () {
    $user = peopleMember();
    $realm = Realm::find($user->active_realm_id);
    $fact = app(ManualEntry::class)->addFact($user, $realm, ['label' => 'Person', 'name' => 'Bas'], 'LIKES', ['label' => 'Artist', 'name' => 'Miles Davis']);
    $artist = collect($fact->payload['nodes'])->firstWhere('label', 'Artist')['id'];

    $this->actingAs($user)->from('/graph/people')->post('/graph/relations', ['person_id' => $artist, 'type' => 'PARENT_OF', 'other_name' => 'Anna'])
        ->assertRedirect('/graph/people')->assertSessionHasErrors('person_id', null, 'addRelation');

    expect(Note::where('realm_id', $realm->id)->count())->toBe(1);
});

it('shows a failing fact post under the fact form only and leaves the other forms untouched', function () {
    $user = peopleMember();
    $fact = ['subject_label' => 'Artist', 'subject_name' => 'Bas', 'type' => 'PARTNER_OF', 'object_label' => 'Artist', 'object_name' => 'Miles Davis'];

    $this->actingAs($user)->from('/graph/people')->post('/graph/facts', $fact)
        ->assertSessionHasErrors('type', null, 'addFact')
        ->assertSessionDoesntHaveErrors(['type'], null, 'addRelation');

    $html = $this->actingAs($user)->get('/graph/people')->getContent();
    preg_match('/<select[^>]*id="relation-type".*?<\/select>/s', $html, $relation);
    preg_match('/<form[^>]*graph\/relations.*?<\/form>/s', $html, $relationForm);

    expect($relation[0])->not->toContain('selected')
        ->and($relationForm[0])->not->toContain('capture__error');
});

it('marks a field with an error as invalid and points it at its error paragraph', function () {
    $user = peopleMember();

    $this->actingAs($user)->from('/graph/people')->post('/graph/people', ['name' => ''])->assertRedirect('/graph/people');

    $html = $this->actingAs($user)->get('/graph/people')->getContent();
    preg_match('/<input[^>]*id="person-name"[^>]*>/', $html, $input);

    expect($input[0])->toContain('aria-invalid="true"')->and($input[0])->toContain('aria-describedby="person-name-error"')
        ->and($html)->toContain('id="person-name-error"')
        ->and($html)->not->toContain('aria-invalid="true" aria-describedby="person-aliases-error"');
});

it('marks the fields of the relation and fact forms with their own errors and leaves valid ones plain', function () {
    $user = peopleMember();
    $fact = ['subject_label' => 'Artist', 'subject_name' => 'Bas', 'type' => 'PARTNER_OF', 'object_label' => 'Artist', 'object_name' => 'Miles Davis'];

    $this->actingAs($user)->from('/graph/people')->post('/graph/facts', $fact)->assertRedirect('/graph/people');

    $html = $this->actingAs($user)->get('/graph/people')->getContent();
    preg_match('/<select[^>]*id="fact-type"[^>]*>/', $html, $type);
    preg_match('/<select[^>]*id="relation-type"[^>]*>/', $html, $relationType);
    preg_match('/<input[^>]*id="fact-subject-name"[^>]*>/', $html, $subject);

    expect($type[0])->toContain('aria-invalid="true"')->and($type[0])->toContain('aria-describedby="fact-type-error"')
        ->and($html)->toContain('id="fact-type-error"')
        ->and($relationType[0])->not->toContain('aria-invalid')
        ->and($subject[0])->not->toContain('aria-invalid');
});

it('adds a fact between existing people by id without creating a second Person node', function () {
    $user = peopleMember();
    $realm = Realm::find($user->active_realm_id);
    $bas = app(ManualEntry::class)->addPerson($user, $realm, 'Bas')->payload['nodes'][0]['id'];

    $this->actingAs($user)->post('/graph/facts', ['subject_id' => $bas, 'type' => 'LIKES', 'object_label' => 'Artist', 'object_name' => 'Miles Davis'])
        ->assertRedirect('/graph/people')->assertSessionHas('status');

    expect(test()->graph()->run('MATCH (p:Person {name: "Bas"}) RETURN p')->count())->toBe(1)
        ->and(test()->graph()->run('MATCH (:Person {name: "Bas"})-[:LIKES]->(:Artist {name: "Miles Davis"}) RETURN 1 AS x')->count())->toBe(1);
});


it('refuses a fact end that is not a visible person', function (string $kind) {
    $user = peopleMember();
    $realm = Realm::find($user->active_realm_id);
    $outsider = peopleMember();
    $foreign = app(ManualEntry::class)->addPerson($outsider, Realm::find($outsider->active_realm_id), 'Eve')->payload['nodes'][0]['id'];
    $fact = app(ManualEntry::class)->addFact($user, $realm, ['label' => 'Person', 'name' => 'Bas'], 'LIKES', ['label' => 'Artist', 'name' => 'Miles Davis']);
    $artist = collect($fact->payload['nodes'])->firstWhere('label', 'Artist')['id'];
    $id = $kind === 'foreign' ? $foreign : ($kind === 'artist' ? $artist : 'nope');

    $this->actingAs($user)->from('/graph/people')->post('/graph/facts', ['subject_id' => $id, 'type' => 'LIKES', 'object_label' => 'Artist', 'object_name' => 'Chet'])
        ->assertRedirect('/graph/people')->assertSessionHasErrors('subject_id', null, 'addFact');

    expect(Note::where('realm_id', $realm->id)->count())->toBe(1);
})->with(['foreign', 'artist', 'unknown']);

it('offers the visible people with a new one first in the fact form', function () {
    $user = peopleMember();
    app(ManualEntry::class)->addPerson($user, Realm::find($user->active_realm_id), 'Bas');

    $html = $this->actingAs($user)->get('/graph/people')->getContent();
    preg_match('/<select[^>]*id="fact-subject-id".*?<\/select>/s', $html, $select);

    expect($select[0])->toMatch('#<option value="">.*?</option>\s*<option value="[^"]+"[^>]*>Bas<#s');
});

it('refuses a relation from a person to themselves and writes nothing', function () {
    $user = peopleMember();
    $realm = Realm::find($user->active_realm_id);
    $bas = app(ManualEntry::class)->addPerson($user, $realm, 'Bas')->payload['nodes'][0]['id'];

    $this->actingAs($user)->from('/graph/people')->post('/graph/relations', ['person_id' => $bas, 'type' => 'PARTNER_OF', 'other_person_id' => $bas, 'visibility' => 'shared'])
        ->assertRedirect('/graph/people')->assertSessionHasErrors('other_person_id', null, 'addRelation');

    expect(Note::where('realm_id', $realm->id)->count())->toBe(1)
        ->and(test()->graph()->run('MATCH ()-[r:PARTNER_OF]->() RETURN 1 AS x')->count())->toBe(0);
});

it('marks the people who are linked to a member of the realm', function () {
    $user = peopleMember();
    $realm = Realm::find($user->active_realm_id);
    $entry = app(ManualEntry::class);
    $linked = $entry->addPerson($user, $realm, 'Linked')->payload['nodes'][0]['id'];
    $entry->addPerson($user, $realm, 'Unlinked');
    $admin = User::factory()->globalAdmin()->create();
    app(\App\Realms\MemberAdministration::class)->linkPerson($admin, \App\Models\RealmMembership::where('user_id', $user->id)->first(), $linked);

    $html = $this->actingAs($user)->get('/graph/people')->assertOk()->getContent();

    expect(substr_count($html, 'graph__member'))->toBe(1)
        ->and($html)->toMatch('/Linked(<\/a>)?\s*<span class="graph__meta graph__member">/')
        ->and($html)->toContain('Member: '.e($user->name))
        ->and(substr_count($html, 'Member: '))->toBe(1);
});
