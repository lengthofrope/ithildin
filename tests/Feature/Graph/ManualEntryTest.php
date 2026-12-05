<?php

use App\Graph\GraphWriteRefused;
use App\Graph\ManualEntry;
use App\Graph\UnknownOntologyType;
use App\Models\Note;
use App\Models\NoteFact;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * A user with the role in a fresh realm.
 *
 * @return array{0: User, 1: Realm}
 */
function manualEntryMember(RealmRole $role = RealmRole::Contributor): array
{
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    return [$user, $realm];
}

/**
 * Run a Cypher query on the test graph and return its rows as arrays.
 *
 * @param array<string, mixed> $parameters
 * @return list<array<string, mixed>>
 */
function manualEntryRows(string $cypher, array $parameters = []): array
{
    $rows = [];

    foreach (test()->graph()->run($cypher, $parameters) as $row) {
        $rows[] = $row->toArray();
    }

    return $rows;
}

it('adds a person as a manual note, a stored fact and a node mentioned in the note', function () {
    [$user, $realm] = manualEntryMember();

    $fact = app(ManualEntry::class)->addPerson($user, $realm, 'Anna', ['Annie'], 1990);

    $note = Note::sole();
    expect($note->text)->toBe('Anna is a person.')
        ->and($note->origin)->toBe(NoteOrigin::Manual)
        ->and($note->realm_id)->toBe($realm->id)
        ->and($note->author_id)->toBe($user->id)
        ->and($fact->note_id)->toBe($note->id)
        ->and(NoteFact::count())->toBe(1);

    $rows = manualEntryRows('MATCH (p:Person)-[m:MENTIONED_IN]->(n:Note) RETURN p.name AS name, p.aliases AS aliases, p.birth_year AS year, p.realm_id AS realm, m.source_note_id AS src, m.author_id AS author, m.visibility AS visibility, n.id AS note');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['name'])->toBe('Anna')
        ->and($rows[0]['year'])->toBe(1990)
        ->and($rows[0]['realm'])->toBe($realm->id)
        ->and($rows[0]['src'])->toBe($note->id)
        ->and($rows[0]['note'])->toBe($note->id)
        ->and($rows[0]['author'])->toBe($user->id)
        ->and($rows[0]['visibility'])->toBe('shared');
});

it('stores a private person with private mentions', function () {
    [$user, $realm] = manualEntryMember();

    app(ManualEntry::class)->addPerson($user, $realm, 'Secret', visibility: NoteVisibility::Private);

    expect(Note::sole()->visibility)->toBe(NoteVisibility::Private)
        ->and(manualEntryRows('MATCH ()-[m:MENTIONED_IN]->() RETURN m.visibility AS v')[0]['v'])->toBe('private');
});

it('refuses readers for both entries and stores nothing', function () {
    [$reader, $realm] = manualEntryMember(RealmRole::ReaderAll);

    expect(fn () => app(ManualEntry::class)->addPerson($reader, $realm, 'Anna'))->toThrow(AuthorizationException::class);
    expect(fn () => app(ManualEntry::class)->addFact($reader, $realm, ['label' => 'Person', 'name' => 'Bas'], 'PARENT_OF', ['label' => 'Person', 'name' => 'Anna']))->toThrow(AuthorizationException::class);

    expect(Note::count())->toBe(0)->and(NoteFact::count())->toBe(0)
        ->and(manualEntryRows('MATCH (n) RETURN n'))->toBe([]);
});

it('adds a fact between two new nodes with a readable note and a sourced edge', function () {
    [$user, $realm] = manualEntryMember();

    $fact = app(ManualEntry::class)->addFact($user, $realm, ['label' => 'Person', 'name' => 'Bas'], 'PARENT_OF', ['label' => 'Person', 'name' => 'Anna']);

    $note = Note::sole();
    expect($note->text)->toBe('Bas is the parent of Anna.')
        ->and($note->origin)->toBe(NoteOrigin::Manual)
        ->and($fact->note_id)->toBe($note->id);

    $rows = manualEntryRows('MATCH (a:Person)-[r:PARENT_OF]->(b:Person) RETURN a.name AS a, b.name AS b, r.source_note_id AS src, r.realm_id AS realm, r.origin AS origin, r.status AS status, r.confidence AS confidence, r.author_id AS author');

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['a' => 'Bas', 'b' => 'Anna', 'src' => $note->id, 'realm' => $realm->id, 'origin' => 'user', 'status' => 'approved', 'confidence' => 1.0, 'author' => $user->id]);
});

it('links existing nodes by id and canonicalises synonyms', function () {
    [$user, $realm] = manualEntryMember();
    $entry = app(ManualEntry::class);

    $person = $entry->addPerson($user, $realm, 'Bas')->payload['nodes'][0]['id'];
    $artist = $entry->addFact($user, $realm, $person, 'LIKES', ['label' => 'Artist', 'name' => 'Miles Davis'])->payload['nodes'][0]['id'];
    $entry->addFact($user, $realm, $person, 'ENJOYS', $artist);

    expect(manualEntryRows('MATCH (:Person {name: "Bas"})-[r:LIKES]->(:Artist {name: "Miles Davis"}) RETURN r'))->toHaveCount(2)
        ->and(Note::orderBy('created_at')->get()->pluck('text')->all())->toContain('Bas likes Miles Davis.');
});

it('refuses an unknown type, a disallowed pair and an unknown node before storing a note', function (array $subject, string $type, array|string $object, string $exception) {
    [$user, $realm] = manualEntryMember();

    expect(fn () => app(ManualEntry::class)->addFact($user, $realm, $subject, $type, $object))->toThrow($exception);

    expect(Note::count())->toBe(0)->and(NoteFact::count())->toBe(0)->and(manualEntryRows('MATCH (n) RETURN n'))->toBe([]);
})->with([
    'unknown type' => [['label' => 'Person', 'name' => 'Bas'], 'ADORES', ['label' => 'Artist', 'name' => 'Miles'], UnknownOntologyType::class],
    'disallowed pair' => [['label' => 'Artist', 'name' => 'Miles'], 'PARENT_OF', ['label' => 'Person', 'name' => 'Bas'], UnknownOntologyType::class],
    'unknown label' => [['label' => 'Spaceship', 'name' => 'Voyager'], 'LIKES', ['label' => 'Artist', 'name' => 'Miles'], UnknownOntologyType::class],
    'missing node id' => [['label' => 'Person', 'name' => 'Bas'], 'LIKES', 'no-such-node', GraphWriteRefused::class],
]);

it('refuses an existing node of another realm', function () {
    [$user, $realm] = manualEntryMember();
    [$other, $otherRealm] = manualEntryMember();
    $foreign = app(ManualEntry::class)->addPerson($other, $otherRealm, 'Eve')->payload['nodes'][0]['id'];

    expect(fn () => app(ManualEntry::class)->addFact($user, $realm, ['label' => 'Person', 'name' => 'Bas'], 'PARENT_OF', $foreign))->toThrow(GraphWriteRefused::class);

    expect(Note::where('realm_id', $realm->id)->count())->toBe(0);
});

it('stores no note and no fact when the graph write is refused', function () {
    [$user, $realm] = manualEntryMember();

    expect(fn () => app(ManualEntry::class)->addPerson($user, $realm, 'Anna', [['nested']]))->toThrow(GraphWriteRefused::class);

    expect(Note::count())->toBe(0)->and(NoteFact::count())->toBe(0)
        ->and(manualEntryRows('MATCH (n) RETURN n'))->toBe([]);
});

it('refuses an existing node the user may not see without revealing its name', function () {
    [$owner, $realm] = manualEntryMember();
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);
    $hidden = app(ManualEntry::class)->addPerson($owner, $realm, 'Secret', visibility: NoteVisibility::Private)->payload['nodes'][0]['id'];

    expect(fn () => app(ManualEntry::class)->addFact($user, $realm, ['label' => 'Person', 'name' => 'Bas'], 'PARENT_OF', $hidden))->toThrow(GraphWriteRefused::class);

    expect(Note::where('author_id', $user->id)->count())->toBe(0);
});

it('refuses an existing Note node as an end of a fact', function () {
    [$user, $realm] = manualEntryMember();
    $entry = app(ManualEntry::class);
    $person = $entry->addPerson($user, $realm, 'Bas');

    expect(fn () => $entry->addFact($user, $realm, $person->payload['nodes'][0]['id'], 'MENTIONED_IN', $person->note_id))->toThrow(GraphWriteRefused::class);

    expect(Note::count())->toBe(1)->and(NoteFact::count())->toBe(1);
});

it('stores the external ids of a new fact end on its node', function () {
    [$user, $realm] = manualEntryMember();

    app(ManualEntry::class)->addFact(
        $user,
        $realm,
        ['label' => 'Person', 'name' => 'Bas'],
        'LIKES',
        ['label' => 'Work', 'name' => 'Arrival', 'external_ids' => ['tmdb:movie/329865']],
    );

    $rows = manualEntryRows('MATCH (w:Work {realm_id: $realm}) RETURN w.external_ids AS ids', ['realm' => $realm->id]);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['ids']->toArray())->toBe(['tmdb:movie/329865']);
});

it('refuses malformed external ids on a new fact end and writes nothing', function (mixed $externalIds) {
    [$user, $realm] = manualEntryMember();

    expect(fn () => app(ManualEntry::class)->addFact(
        $user,
        $realm,
        ['label' => 'Person', 'name' => 'Bas'],
        'LIKES',
        ['label' => 'Work', 'name' => 'Arrival', 'external_ids' => $externalIds],
    ))->toThrow(GraphWriteRefused::class);

    expect(Note::count())->toBe(0)
        ->and(manualEntryRows('MATCH (n) RETURN n'))->toBe([]);
})->with([
    'not a list' => ['tmdb:movie/329865'],
    'no source' => [['329865']],
    'empty value' => [['tmdb:']],
    'empty source' => [[':329865']],
    'not a string' => [[329865]],
    'blank' => [['  ']],
    'trailing newline' => [["tmdb:movie/329865\n"]],
]);

it('keeps each external id of a new fact end once', function () {
    [$user, $realm] = manualEntryMember();

    app(ManualEntry::class)->addFact(
        $user,
        $realm,
        ['label' => 'Person', 'name' => 'Bas'],
        'LIKES',
        ['label' => 'Work', 'name' => 'Arrival', 'external_ids' => ['tmdb:movie/329865', 'tmdb:movie/329865']],
    );

    $rows = manualEntryRows('MATCH (w:Work {realm_id: $realm}) RETURN w.external_ids AS ids', ['realm' => $realm->id]);

    expect($rows[0]['ids']->toArray())->toBe(['tmdb:movie/329865']);
});
