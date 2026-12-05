<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionReview;
use App\Extraction\ExtractionStatus;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use App\Models\Note;
use App\Models\NoteFact;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create(['name' => 'Bas']);
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
});

/**
 * A user with the role in the realm.
 */
function reviewMember(Realm $realm, RealmRole $role): User
{
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    return $user;
}

/**
 * A captured note of the author with a proposed extraction holding the given items.
 *
 * @param list<array<string, mixed>> $items item attributes; kind, key and proposal are required
 */
function reviewExtraction(User $author, Realm $realm, array $items, NoteVisibility $visibility = NoteVisibility::Shared): Extraction
{
    $note = Note::factory()->create([
        'realm_id' => $realm->id,
        'author_id' => $author->id,
        'visibility' => $visibility,
        'origin' => NoteOrigin::Capture,
        'text' => 'I am a big fan of Björk',
    ]);
    $extraction = Extraction::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'status' => ExtractionStatus::Proposed]);

    foreach ($items as $item) {
        $extraction->items()->create([
            'realm_id' => $realm->id,
            'status' => ExtractionItemStatus::Proposed,
            'confidence' => null,
            ...$item,
        ]);
    }

    return $extraction;
}

/**
 * The items of "Bas likes Björk": two new nodes and the edge between them.
 *
 * @return list<array<string, mixed>>
 */
function likesItems(float $confidence = 0.8, ?string $validFrom = null): array
{
    return [
        ['kind' => 'node', 'key' => 'me', 'proposal' => ['label' => 'Person', 'properties' => ['name' => 'Bas']]],
        ['kind' => 'node', 'key' => 'bjork', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'Björk']]],
        ['kind' => 'edge', 'key' => 'me-LIKES->bjork', 'proposal' => ['from' => 'me', 'type' => 'LIKES', 'to' => 'bjork', 'valid_from' => $validFrom], 'confidence' => $confidence],
    ];
}

dataset('reviewers', [
    'the author' => [fn () => test()->author, true],
    'a realm admin' => [fn () => reviewMember(test()->realm, RealmRole::RealmAdmin), true],
    'a global admin' => [fn () => User::factory()->create(['is_global_admin' => true]), true],
    'another contributor' => [fn () => reviewMember(test()->realm, RealmRole::Contributor), false],
    'a reader of all shared notes' => [fn () => reviewMember(test()->realm, RealmRole::ReaderAll), false],
    'a realm admin of another realm' => [fn () => reviewMember(Realm::factory()->create(), RealmRole::RealmAdmin), false],
]);

it('lets the author, realm admins and global admins view and decide, and refuses everyone else', function (Closure $user, bool $allowed) {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    $reviewer = $user();

    expect(Gate::forUser($reviewer)->allows('view', $extraction))->toBe($allowed)
        ->and(Gate::forUser($reviewer)->allows('decide', $extraction))->toBe($allowed);
})->with('reviewers');

it('refuses the author once they may no longer write in the realm', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    app(MembershipManager::class)->changeRole($this->author, $this->realm, RealmRole::ReaderAll);

    expect(Gate::forUser($this->author)->allows('decide', $extraction))->toBeFalse()
        ->and(Gate::forUser($this->author)->allows('view', $extraction))->toBeFalse();
});

/**
 * Run a Cypher query on the test graph and return its rows as arrays.
 *
 * @param array<string, mixed> $parameters
 * @return list<array<string, mixed>>
 */
function reviewRows(string $cypher, array $parameters = []): array
{
    $rows = [];

    foreach (test()->graph()->run($cypher, $parameters) as $row) {
        $rows[] = $row->toArray();
    }

    return $rows;
}

/**
 * The item of the extraction with the key.
 */
function reviewItem(Extraction $extraction, string $key): ExtractionItem
{
    return $extraction->items()->where('key', $key)->sole();
}

/**
 * Approve the items with the keys, in order, as the user.
 */
function approveKeys(User $user, Extraction $extraction, string ...$keys): void
{
    foreach ($keys as $key) {
        app(ExtractionReview::class)->approve($user, reviewItem($extraction, $key));
    }
}

it('writes an approved edge with the note as source, user origin, approved status, its confidence and the note time and visibility', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems(0.8), NoteVisibility::Private);
    $note = $extraction->note;

    approveKeys($this->author, $extraction, 'me', 'bjork', 'me-LIKES->bjork');

    $rows = reviewRows('MATCH (p:Person)-[r:LIKES]->(a:Artist) RETURN p.name AS person, a.name AS artist, properties(r) AS r, toString(r.valid_from) AS valid_from');
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['person'])->toBe('Bas')
        ->and($rows[0]['artist'])->toBe('Björk');

    $edge = $rows[0]['r']->toArray();
    expect($edge['source_note_id'])->toBe($note->id)
        ->and($edge['origin'])->toBe('user')
        ->and($edge['status'])->toBe('approved')
        ->and($edge['confidence'])->toBe(0.8)
        ->and($edge['visibility'])->toBe('private')
        ->and($edge['author_id'])->toBe($this->author->id)
        ->and($edge['realm_id'])->toBe($this->realm->id)
        ->and(CarbonImmutable::parse($rows[0]['valid_from'])->getTimestamp())->toBe($note->created_at->getTimestamp());

    $item = reviewItem($extraction, 'me-LIKES->bjork');
    expect($item->status)->toBe(ExtractionItemStatus::Approved)
        ->and($item->decided_by)->toBe($this->author->id)
        ->and($item->decided_at)->not->toBeNull();

    $facts = NoteFact::query()->where('note_id', $note->id)->orderBy('id')->get();
    expect($facts)->toHaveCount(3)
        ->and($facts[2]->payload['edges'][0])->toMatchArray(['type' => 'LIKES', 'confidence' => 0.8])
        ->and(CarbonImmutable::parse($facts[2]->payload['edges'][0]['valid_from'])->getTimestamp())->toBe($note->created_at->getTimestamp());
});

it('starts an approved edge at its proposed valid_from', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems(0.6, '2019-06'));

    approveKeys($this->author, $extraction, 'me', 'bjork', 'me-LIKES->bjork');

    $rows = reviewRows('MATCH ()-[r:LIKES]->() RETURN toString(r.valid_from) AS valid_from');
    expect(CarbonImmutable::parse($rows[0]['valid_from'])->toDateString())->toBe('2019-06-01');
});

it('writes an approved node mentioned in the note without any other edge', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());

    approveKeys($this->author, $extraction, 'me');

    $rows = reviewRows('MATCH (p:Person)-[m:MENTIONED_IN]->(n) RETURN p.name AS name, p.realm_id AS realm, n.id AS note');
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['name' => 'Bas', 'realm' => $this->realm->id, 'note' => $extraction->note_id])
        ->and(reviewRows('MATCH (:Person)-[r]->() WHERE type(r) <> "MENTIONED_IN" RETURN r'))->toBe([]);
});

it('leaves the graph unchanged until an item is approved and never writes a rejected item', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());

    expect(reviewRows('MATCH (n) RETURN n'))->toBe([]);

    foreach (['me-LIKES->bjork', 'bjork', 'me'] as $key) {
        app(ExtractionReview::class)->reject($this->author, reviewItem($extraction, $key));
    }

    expect(reviewRows('MATCH (n) RETURN n'))->toBe([])
        ->and(NoteFact::count())->toBe(0)
        ->and($extraction->items()->pluck('status')->unique()->all())->toBe([ExtractionItemStatus::Rejected])
        ->and(reviewItem($extraction, 'me')->decided_by)->toBe($this->author->id);
});

it('refuses decisions of a user who may not review the note and writes nothing', function () {
    $extraction = reviewExtraction($this->author, $this->realm, likesItems());
    $other = reviewMember($this->realm, RealmRole::Contributor);

    expect(fn () => app(ExtractionReview::class)->approve($other, reviewItem($extraction, 'me')))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ExtractionReview::class)->reject($other, reviewItem($extraction, 'me')))->toThrow(AuthorizationException::class)
        ->and(reviewItem($extraction, 'me')->status)->toBe(ExtractionItemStatus::Proposed)
        ->and(reviewRows('MATCH (n) RETURN n'))->toBe([]);
});
