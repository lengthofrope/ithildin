<?php

use App\Extraction\ExtractionStatus;
use App\Extraction\ReviewQueue;
use App\Models\Extraction;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create();
    $this->other = User::factory()->create();
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($this->other, $this->realm, RealmRole::Contributor);

    queueExtraction($this->author, $this->realm);
    queueExtraction($this->author, $this->realm, visibility: NoteVisibility::Private);
    queueExtraction($this->other, $this->realm, visibility: NoteVisibility::Private);
    queueExtraction($this->other, $this->realm);

    foreach ([ExtractionStatus::Queued, ExtractionStatus::Running, ExtractionStatus::Failed, ExtractionStatus::Reviewed, ExtractionStatus::Superseded] as $closed) {
        queueExtraction($this->author, $this->realm, $closed);
    }

    $withdrawn = queueExtraction($this->author, $this->realm);
    DB::table('notes')->where('id', $withdrawn->note_id)->update(['withdrawn_at' => now()]);

    $elsewhere = Realm::factory()->create();
    app(MembershipManager::class)->add($this->author, $elsewhere, RealmRole::Contributor);
    queueExtraction($this->author, $elsewhere);
});

/**
 * A note of the author in the realm with an extraction in the status.
 */
function queueExtraction(User $author, Realm $realm, ExtractionStatus $status = ExtractionStatus::Proposed, NoteVisibility $visibility = NoteVisibility::Shared): Extraction
{
    $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id, 'visibility' => $visibility]);

    return Extraction::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'status' => $status]);
}

/**
 * A user with the role in the realm.
 */
function queueMember(Realm $realm, RealmRole $role): User
{
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    return $user;
}

it('counts the open extractions of the user\'s own notes in the active realm for a contributor', function () {
    expect(app(ReviewQueue::class)->count($this->author, $this->realm))->toBe(2)
        ->and(app(ReviewQueue::class)->count($this->other, $this->realm))->toBe(2);
});

it('counts every open extraction of the realm, private notes included, for realm admins and global admins', function () {
    $realmAdmin = queueMember($this->realm, RealmRole::RealmAdmin);
    $globalAdmin = User::factory()->create(['is_global_admin' => true]);

    expect(app(ReviewQueue::class)->count($realmAdmin, $this->realm))->toBe(4)
        ->and(app(ReviewQueue::class)->count($globalAdmin, $this->realm))->toBe(4);
});

it('counts nothing for readers, outsiders and an author who may no longer write', function () {
    $readerAll = queueMember($this->realm, RealmRole::ReaderAll);
    $outsider = queueMember(Realm::factory()->create(), RealmRole::RealmAdmin);
    app(MembershipManager::class)->changeRole($this->author, $this->realm, RealmRole::ReaderOwn);

    expect(app(ReviewQueue::class)->count($readerAll, $this->realm))->toBe(0)
        ->and(app(ReviewQueue::class)->count($outsider, $this->realm))->toBe(0)
        ->and(app(ReviewQueue::class)->count($this->author, $this->realm))->toBe(0);
});
