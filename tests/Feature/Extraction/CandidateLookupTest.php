<?php

use App\Extraction\CandidateLookup;
use App\Graph\EdgeWrite;
use App\Graph\GraphSchema;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create();
    $this->other = User::factory()->create();
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($this->other, $this->realm, RealmRole::Contributor);
});

/**
 * Write `Person LIKES <label>` from a note of the author with the given visibility, with the given node ids and names.
 */
function candidateFact(Note $note, string $personId, string $personName, string $label, string $targetId, string $targetName): void
{
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $note->realm_id,
        provenance: new Provenance(authorId: $note->author_id, visibility: $note->visibility, sourceNoteId: $note->id),
        nodes: [
            new NodeWrite('Person', $personId, ['name' => $personName]),
            new NodeWrite($label, $targetId, [$label === 'Work' ? 'title' : 'name' => $targetName]),
        ],
        edges: [new EdgeWrite('LIKES', $personId, $targetId)],
    ));
}

it('returns the visible nodes of the realm whose names appear in the note, with id, label and name', function () {
    $shared = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->other->id, 'visibility' => NoteVisibility::Shared]);
    candidateFact($shared, 'person-anna', 'Anna', 'Artist', 'artist-bjork', 'Björk');
    candidateFact($shared, 'person-cas', 'Cas', 'Work', 'work-dune', 'Dune');
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id, 'text' => 'Anna listened to Björk while reading Dune']);

    $candidates = app(CandidateLookup::class)->lookup($note);

    expect(collect($candidates)->map(fn (array $candidate) => array_intersect_key($candidate, array_flip(['id', 'label', 'name'])))->keyBy('id')->all())->toEqualCanonicalizing([
        'person-anna' => ['id' => 'person-anna', 'label' => 'Person', 'name' => 'Anna'],
        'artist-bjork' => ['id' => 'artist-bjork', 'label' => 'Artist', 'name' => 'Björk'],
        'work-dune' => ['id' => 'work-dune', 'label' => 'Work', 'name' => 'Dune'],
    ]);
});

it('never returns a node of another realm or a node only another author\'s private note mentions', function () {
    $elsewhere = Realm::factory()->create();
    app(MembershipManager::class)->add($this->author, $elsewhere, RealmRole::Contributor);
    candidateFact(Note::factory()->create(['realm_id' => $elsewhere->id, 'author_id' => $this->author->id]), 'person-anna-2', 'Anna', 'Artist', 'artist-bjork-2', 'Björk');
    candidateFact(Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->other->id, 'visibility' => NoteVisibility::Private]), 'person-anna-3', 'Anna', 'Artist', 'artist-bjork-3', 'Björk');
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id, 'text' => 'Anna listened to Björk']);

    expect(app(CandidateLookup::class)->lookup($note))->toBe([]);
});

it('returns nodes from the author\'s own private notes', function () {
    candidateFact(Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id, 'visibility' => NoteVisibility::Private]), 'person-anna', 'Anna', 'Artist', 'artist-bjork', 'Björk');
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id, 'text' => 'Björk again']);

    expect(array_column(app(CandidateLookup::class)->lookup($note), 'id'))->toBe(['artist-bjork']);
});

it('finds a node by its alias and survives Lucene syntax in the note', function () {
    $shared = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->other->id]);
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: $this->other->id, visibility: NoteVisibility::Shared, sourceNoteId: $shared->id),
        nodes: [
            new NodeWrite('Person', 'person-anna', ['name' => 'Anna']),
            new NodeWrite('Artist', 'artist-prince', ['name' => 'Prince', 'aliases' => ['TAFKAP']]),
        ],
        edges: [new EdgeWrite('LIKES', 'person-anna', 'artist-prince')],
    ));
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id, 'text' => 'TAFKAP (AND) "OR" title:x* ~ [1 TO 2] \\ / !']);

    expect(array_column(app(CandidateLookup::class)->lookup($note), 'id'))->toBe(['artist-prince']);
});

it('caps the candidates at twenty', function () {
    $shared = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->other->id]);
    foreach (range(1, 25) as $i) {
        candidateFact($shared, "person-{$i}", "Anna {$i}", 'Artist', "artist-{$i}", "Band {$i}");
    }
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id, 'text' => 'Anna saw a band']);

    expect(app(CandidateLookup::class)->lookup($note))->toHaveCount(20);
});

it('returns nothing for a note without words', function () {
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id, 'text' => '!!! ...']);

    expect(app(CandidateLookup::class)->lookup($note))->toBe([]);
});
