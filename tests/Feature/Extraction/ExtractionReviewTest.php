<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionStatus;
use App\Models\Extraction;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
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
