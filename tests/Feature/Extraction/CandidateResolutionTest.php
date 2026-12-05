<?php

use App\Extraction\CandidateLookup;
use App\Extraction\ExtractionPrompt;
use App\Graph\EdgeWrite;
use App\Graph\GraphSchema;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\ModelProviders\ModelClientFactory;
use App\Models\Note;
use App\Models\Realm;
use App\Models\RealmMembership;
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
    $this->author = User::factory()->create(['name' => 'Bas']);
    $this->other = User::factory()->create();
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($this->other, $this->realm, RealmRole::Contributor);
});

/**
 * Write the edges between the given nodes from a note of the user, with the note's visibility, as one graph write.
 *
 * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $nodes label, id and properties
 * @param list<array{0: string, 1: string, 2: string}> $edges type, from id and to id
 */
function resolutionFacts(Realm $realm, User $user, array $nodes, array $edges, NoteVisibility $visibility = NoteVisibility::Shared, ?CarbonImmutable $validTo = null): void
{
    $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id, 'visibility' => $visibility]);
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $realm->id,
        provenance: new Provenance(
            authorId: $user->id,
            visibility: $visibility,
            sourceNoteId: $note->id,
            validFrom: $validTo === null ? null : $validTo->subYear(),
            validTo: $validTo,
        ),
        nodes: array_map(fn (array $node) => new NodeWrite($node[0], $node[1], $node[2]), $nodes),
        edges: array_map(fn (array $edge) => new EdgeWrite(...$edge), $edges),
    ));
}

/**
 * Link the user to the person node in the realm.
 */
function linkResolutionPerson(User $user, Realm $realm, string $nodeId): void
{
    RealmMembership::query()->where('user_id', $user->id)->where('realm_id', $realm->id)->update(['person_node_id' => $nodeId]);
}

/**
 * A note by the author in the test realm.
 */
function resolutionNote(string $text, ?User $author = null): Note
{
    return Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => ($author ?? test()->author)->id, 'text' => $text]);
}

it('puts the node found by alias in fulltext and by name embedding at the top, with a score per candidate', function () {
    resolutionFacts($this->realm, $this->other, [
        ['Person', 'person-jan', ['name' => 'Jan', 'aliases' => ['dad']]],
        ['Work', 'work-turntable-manual', ['title' => 'Turntable manual']],
        ['Person', 'person-kees', ['name' => 'Kees']],
    ], [['OWNS', 'person-jan', 'work-turntable-manual'], ['LIKES', 'person-kees', 'work-turntable-manual']]);

    $candidates = app(CandidateLookup::class)->lookup(resolutionNote('dad bought a turntable'));

    expect($candidates[0]['id'])->toBe('person-jan')
        ->and($candidates[0]['role'])->toBe('name')
        ->and(collect($candidates)->every(fn (array $candidate) => is_float($candidate['score']) && $candidate['score'] > 0))->toBeTrue()
        ->and(array_column($candidates, 'score'))->toBe(collect($candidates)->pluck('score')->sortDesc()->values()->all())
        ->and(array_column($candidates, 'id'))->not->toContain('person-kees');
});

it('finds a node by name embedding alone when the fulltext index has no match', function () {
    resolutionFacts($this->realm, $this->other, [
        ['Person', 'person-anna', ['name' => 'Anna']],
        ['Artist', 'artist-bjork', ['name' => 'Björk']],
    ], [['LIKES', 'person-anna', 'artist-bjork']]);
    $client = app(ModelClientFactory::class)->embeddings($this->realm);
    app(GraphWriter::class)->setNameEmbeddings($this->realm->id, $client->model()->id, [
        ['id' => 'artist-bjork', 'text' => 'Björk', 'embedding' => $client->embedDocuments(['Gudmundsdottir'])[0]],
    ]);

    $candidates = app(CandidateLookup::class)->lookup(resolutionNote('gudmundsdottir sang'));

    expect(array_column($candidates, 'id'))->toBe(['artist-bjork'])
        ->and($candidates[0]['role'])->toBe('name');
});

it('caps the merged candidates at twenty', function () {
    foreach (range(1, 15) as $i) {
        resolutionFacts($this->realm, $this->other, [['Person', "person-{$i}", ['name' => "Anna {$i}"]], ['Artist', "artist-{$i}", ['name' => "Band {$i}"]]], [['LIKES', "person-{$i}", "artist-{$i}"]]);
    }

    expect(app(CandidateLookup::class)->lookup(resolutionNote('Anna saw a band')))->toHaveCount(20);
});

it('puts the author\'s linked person first with role author, and the prompt names it for I, me and my', function () {
    resolutionFacts($this->realm, $this->author, [['Person', 'person-bas', ['name' => 'Bas']], ['Genre', 'genre-trip-hop', ['name' => 'trip-hop']]], [['LIKES', 'person-bas', 'genre-trip-hop']]);
    linkResolutionPerson($this->author, $this->realm, 'person-bas');
    $note = resolutionNote('I like trip-hop');

    $candidates = app(CandidateLookup::class)->lookup($note);
    $prompt = app(ExtractionPrompt::class)->messages($note, $candidates)[1]['content'];

    expect($candidates[0])->toMatchArray(['id' => 'person-bas', 'label' => 'Person', 'name' => 'Bas', 'role' => 'author'])
        ->and(collect($candidates)->where('id', 'person-bas'))->toHaveCount(1)
        ->and($prompt)->toContain('[person-bas] Person: Bas (the author: I, me, my)');
});

it('adds the linked person even when no visible edge reaches it yet', function () {
    resolutionFacts($this->realm, $this->other, [['Person', 'person-bas', ['name' => 'Bas']], ['Genre', 'genre-jazz', ['name' => 'jazz']]], [['LIKES', 'person-bas', 'genre-jazz']], NoteVisibility::Private);
    linkResolutionPerson($this->author, $this->realm, 'person-bas');

    expect(app(CandidateLookup::class)->lookup(resolutionNote('I like trip-hop'))[0]['id'] ?? null)->toBe('person-bas');
});

it('adds no author candidate for a member without a linked person', function () {
    resolutionFacts($this->realm, $this->author, [['Person', 'person-bas', ['name' => 'Bas']], ['Genre', 'genre-trip-hop', ['name' => 'trip-hop']]], [['LIKES', 'person-bas', 'genre-trip-hop']]);

    $candidates = app(CandidateLookup::class)->lookup(resolutionNote('I like trip-hop'));

    expect(array_column($candidates, 'role'))->not->toContain('author');
});

it('resolves "my sister" through the author\'s SIBLING_OF edge to one candidate with the phrase', function () {
    resolutionFacts($this->realm, $this->author, [['Person', 'person-bas', ['name' => 'Bas']], ['Person', 'person-eva', ['name' => 'Eva']]], [['SIBLING_OF', 'person-bas', 'person-eva']]);
    linkResolutionPerson($this->author, $this->realm, 'person-bas');
    $note = resolutionNote('My sister visited');

    $candidates = app(CandidateLookup::class)->lookup($note);
    $prompt = app(ExtractionPrompt::class)->messages($note, $candidates)[1]['content'];

    expect($candidates[1])->toMatchArray(['id' => 'person-eva', 'role' => 'relation', 'phrase' => 'my sister', 'ambiguous' => false])
        ->and($prompt)->toContain('[person-eva] Person: Eva ("my sister")');
});

it('follows the direction of each relational term', function () {
    resolutionFacts($this->realm, $this->author, [
        ['Person', 'person-bas', ['name' => 'Bas']],
        ['Person', 'person-jan', ['name' => 'Jan']],
        ['Person', 'person-tim', ['name' => 'Tim']],
        ['Person', 'person-lot', ['name' => 'Lot']],
    ], [['PARENT_OF', 'person-jan', 'person-bas'], ['PARENT_OF', 'person-bas', 'person-tim'], ['PARTNER_OF', 'person-lot', 'person-bas']]);
    linkResolutionPerson($this->author, $this->realm, 'person-bas');

    $candidates = collect(app(CandidateLookup::class)->lookup(resolutionNote('Dad, my son and my wife came over')))->where('role', 'relation');

    expect($candidates->pluck('id', 'phrase')->all())->toBe(['dad' => 'person-jan', 'my son' => 'person-tim', 'my wife' => 'person-lot']);
});

it('marks a phrase with several matches as ambiguous and offers every match', function () {
    resolutionFacts($this->realm, $this->author, [
        ['Person', 'person-bas', ['name' => 'Bas']],
        ['Person', 'person-eva', ['name' => 'Eva']],
        ['Person', 'person-iris', ['name' => 'Iris']],
    ], [['SIBLING_OF', 'person-bas', 'person-eva'], ['SIBLING_OF', 'person-iris', 'person-bas']]);
    linkResolutionPerson($this->author, $this->realm, 'person-bas');
    $note = resolutionNote('my sister called');

    $candidates = app(CandidateLookup::class)->lookup($note);
    $prompt = app(ExtractionPrompt::class)->messages($note, $candidates)[1]['content'];

    expect(collect($candidates)->where('role', 'relation')->map(fn (array $c) => [$c['id'], $c['phrase'], $c['ambiguous']])->values()->all())
        ->toEqualCanonicalizing([['person-eva', 'my sister', true], ['person-iris', 'my sister', true]])
        ->and($prompt)->toContain('[person-eva] Person: Eva ("my sister", ambiguous)');
});

it('adds no relational candidate without a matching relation or without a linked person', function () {
    resolutionFacts($this->realm, $this->author, [['Person', 'person-bas', ['name' => 'Bas']], ['Person', 'person-eva', ['name' => 'Eva']]], [['SIBLING_OF', 'person-bas', 'person-eva']]);

    $unlinked = app(CandidateLookup::class)->lookup(resolutionNote('my sister called'));
    linkResolutionPerson($this->author, $this->realm, 'person-bas');
    $linked = app(CandidateLookup::class)->lookup(resolutionNote('my partner called'));

    expect(array_column($unlinked, 'role'))->not->toContain('relation')
        ->and(array_column($linked, 'role'))->not->toContain('relation');
});

it('never resolves a relation through an edge the author cannot see or that is closed', function () {
    resolutionFacts($this->realm, $this->author, [['Person', 'person-bas', ['name' => 'Bas']], ['Genre', 'genre-jazz', ['name' => 'jazz']]], [['LIKES', 'person-bas', 'genre-jazz']]);
    resolutionFacts($this->realm, $this->other, [['Person', 'person-mila', ['name' => 'Mila']]], [['SIBLING_OF', 'person-bas', 'person-mila']], NoteVisibility::Private);
    resolutionFacts($this->realm, $this->author, [['Person', 'person-lot', ['name' => 'Lot']]], [['PARTNER_OF', 'person-bas', 'person-lot']], validTo: CarbonImmutable::now()->subMonth());
    linkResolutionPerson($this->author, $this->realm, 'person-bas');

    $ids = array_column(app(CandidateLookup::class)->lookup(resolutionNote('my sister and my partner')), 'id');

    expect($ids)->not->toContain('person-mila')->not->toContain('person-lot');
});

it('never returns name candidates of another realm or reached only through edges the author cannot see', function () {
    $elsewhere = Realm::factory()->create();
    app(MembershipManager::class)->add($this->author, $elsewhere, RealmRole::Contributor);
    resolutionFacts($elsewhere, $this->author, [['Person', 'person-anna-2', ['name' => 'Anna']], ['Artist', 'artist-moon-2', ['name' => 'Moon Duo']]], [['LIKES', 'person-anna-2', 'artist-moon-2']]);
    resolutionFacts($this->realm, $this->other, [['Person', 'person-anna-3', ['name' => 'Anna']], ['Artist', 'artist-moon-3', ['name' => 'Moon Duo']]], [['LIKES', 'person-anna-3', 'artist-moon-3']], NoteVisibility::Private);

    expect(app(CandidateLookup::class)->lookup(resolutionNote('Anna loves Moon Duo')))->toBe([]);
});

it('never returns a cross-realm node as the author candidate', function () {
    $elsewhere = Realm::factory()->create();
    app(MembershipManager::class)->add($this->author, $elsewhere, RealmRole::Contributor);
    resolutionFacts($elsewhere, $this->author, [['Person', 'person-bas-2', ['name' => 'Bas']], ['Genre', 'genre-jazz-2', ['name' => 'jazz']]], [['LIKES', 'person-bas-2', 'genre-jazz-2']]);
    linkResolutionPerson($this->author, $this->realm, 'person-bas-2');

    expect(app(CandidateLookup::class)->lookup(resolutionNote('I like jazz')))->toBe([]);
});
