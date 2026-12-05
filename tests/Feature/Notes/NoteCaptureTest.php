<?php

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteCapture;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

/**
 * A user and a realm the user is a member of.
 *
 * @return array{0: User, 1: Realm}
 */
function memberWithRealm(): array
{
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);

    return [$user, $realm];
}

it('creates one shared capture note with author and realm by default', function () {
    [$user, $realm] = memberWithRealm();

    $result = app(NoteCapture::class)->capture($user, $realm, 'Met Anna at the market.');

    expect($result->created)->toBeTrue()
        ->and(Note::count())->toBe(1)
        ->and($result->note->realm_id)->toBe($realm->id)
        ->and($result->note->author_id)->toBe($user->id)
        ->and($result->note->visibility)->toBe(NoteVisibility::Shared)
        ->and($result->note->origin)->toBe(NoteOrigin::Capture)
        ->and($result->note->created_at)->not->toBeNull();
});

it('stores a private note and trims nothing from the text', function () {
    [$user, $realm] = memberWithRealm();

    $note = app(NoteCapture::class)->capture($user, $realm, "  hello\n", NoteVisibility::Private)->note;

    expect($note->visibility)->toBe(NoteVisibility::Private)->and($note->text)->toBe("  hello\n");
});

it('rejects empty, whitespace-only and over-long text', function (string $text) {
    [$user, $realm] = memberWithRealm();

    expect(fn () => app(NoteCapture::class)->capture($user, $realm, $text))->toThrow(ValidationException::class);
    expect(Note::count())->toBe(0);
})->with([
    'empty' => [''],
    'whitespace' => ["  \n\t "],
    'too long' => [str_repeat('a', 20001)],
]);

it('accepts text of exactly 20,000 characters', function () {
    [$user, $realm] = memberWithRealm();

    app(NoteCapture::class)->capture($user, $realm, str_repeat('a', 20000));

    expect(Note::count())->toBe(1);
});

it('returns the existing note for a replayed client id, also with different text', function () {
    [$user, $realm] = memberWithRealm();
    $capture = app(NoteCapture::class);

    $first = $capture->capture($user, $realm, 'original', clientId: 'c-1');
    $replay = $capture->capture($user, $realm, 'different', clientId: 'c-1');

    expect($first->created)->toBeTrue()
        ->and($replay->created)->toBeFalse()
        ->and($replay->note->id)->toBe($first->note->id)
        ->and($replay->note->text)->toBe('original')
        ->and(Note::count())->toBe(1);
});

it('gives another author with the same client id a separate note', function () {
    [$user, $realm] = memberWithRealm();
    $other = User::factory()->create();
    app(MembershipManager::class)->add($other, $realm, RealmRole::Contributor);

    app(NoteCapture::class)->capture($user, $realm, 'one', clientId: 'c-1');
    $second = app(NoteCapture::class)->capture($other, $realm, 'two', clientId: 'c-1');

    expect($second->created)->toBeTrue()->and(Note::count())->toBe(2);
});

it('refuses a realm the user may not be in and creates nothing', function () {
    [$user] = memberWithRealm();
    $foreign = Realm::factory()->create();

    expect(fn () => app(NoteCapture::class)->capture($user, $foreign, 'secret'))->toThrow(AuthorizationException::class);
    expect(Note::count())->toBe(0);
});

it('refuses a reader of the realm and creates nothing', function (RealmRole $role) {
    $reader = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($reader, $realm, $role);

    expect(fn () => app(NoteCapture::class)->capture($reader, $realm, 'not allowed'))
        ->toThrow(AuthorizationException::class);
    expect(Note::count())->toBe(0);
})->with([
    'reader_own' => [RealmRole::ReaderOwn],
    'reader_all' => [RealmRole::ReaderAll],
]);

it('refuses a replay into a realm the user lost access to without leaking the note', function () {
    [$user, $realm] = memberWithRealm();
    app(NoteCapture::class)->capture($user, $realm, 'old', clientId: 'c-1');
    $foreign = Realm::factory()->create();

    expect(fn () => app(NoteCapture::class)->capture($user, $foreign, 'old', clientId: 'c-1'))
        ->toThrow(AuthorizationException::class);
});

it('returns the note a concurrent request inserted first for the same client id, also inside a transaction', function () {
    [$user, $realm] = memberWithRealm();
    $racedId = (string) Str::uuid();
    $raced = false;
    DB::listen(function (QueryExecuted $query) use (&$raced, $user, $realm, $racedId): void {
        if ($raced || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, '"notes"')) {
            return;
        }

        $raced = true;
        DB::table('notes')->insert([
            'id' => $racedId,
            'realm_id' => $realm->id,
            'author_id' => $user->id,
            'text' => 'first',
            'visibility' => NoteVisibility::Shared->value,
            'origin' => NoteOrigin::Capture->value,
            'client_id' => 'c-race',
        ]);
    });

    $result = DB::transaction(fn () => app(NoteCapture::class)->capture($user, $realm, 'second', clientId: 'c-race'));

    expect($result->created)->toBeFalse()
        ->and($result->note->id)->toBe($racedId)
        ->and(Note::count())->toBe(1);
});

it('stores the given origin and defaults to capture', function () {
    [$user, $realm] = memberWithRealm();

    $manual = app(NoteCapture::class)->capture($user, $realm, 'Bas is a person.', origin: NoteOrigin::Manual)->note;
    $plain = app(NoteCapture::class)->capture($user, $realm, 'Plain note.')->note;

    expect($manual->origin)->toBe(NoteOrigin::Manual)->and($plain->origin)->toBe(NoteOrigin::Capture);
});

it('stores the import origin, batch id and metadata of an imported note', function () {
    [$user, $realm] = memberWithRealm();
    $batch = App\Models\ImportBatch::factory()->create(['realm_id' => $realm->id]);

    $note = app(NoteCapture::class)->capture(
        $user,
        $realm,
        'A paragraph from the Word file.',
        origin: NoteOrigin::Import,
        importBatchId: $batch->id,
        metadata: ['section' => 'Intro', 'page' => 2],
    )->note->fresh();

    expect($note->origin)->toBe(NoteOrigin::Import)
        ->and($note->import_batch_id)->toBe($batch->id)
        ->and($note->metadata)->toBe(['section' => 'Intro', 'page' => 2]);
});

it('leaves the import batch id and metadata empty for a plain capture', function () {
    [$user, $realm] = memberWithRealm();

    $note = app(NoteCapture::class)->capture($user, $realm, 'Plain note.')->note->fresh();

    expect($note->import_batch_id)->toBeNull()->and($note->metadata)->toBeNull();
});

it('refuses an import batch of another realm and stores no note', function () {
    [$user, $realm] = memberWithRealm();
    $foreign = App\Models\ImportBatch::factory()->create();

    expect(fn () => app(NoteCapture::class)->capture(
        $user,
        $realm,
        'A paragraph from the Word file.',
        origin: NoteOrigin::Import,
        importBatchId: $foreign->id,
    ))->toThrow(InvalidArgumentException::class);

    expect(Note::query()->count())->toBe(0);
});

it('refuses an import note without a batch id', function () {
    [$user, $realm] = memberWithRealm();

    app(NoteCapture::class)->capture($user, $realm, 'Imported text.', origin: NoteOrigin::Import);
})->throws(InvalidArgumentException::class);

it('refuses a batch id on a note that is not an import note', function (NoteOrigin $origin) {
    [$user, $realm] = memberWithRealm();
    $batch = App\Models\ImportBatch::factory()->create(['realm_id' => $realm->id]);

    app(NoteCapture::class)->capture($user, $realm, 'Plain text.', origin: $origin, importBatchId: $batch->id);
})->with([NoteOrigin::Capture, NoteOrigin::Manual])->throws(InvalidArgumentException::class);

it('checks the origin and batch pair before the write right', function () {
    [$user] = memberWithRealm();

    app(NoteCapture::class)->capture($user, Realm::factory()->create(), 'Imported text.', origin: NoteOrigin::Import);
})->throws(InvalidArgumentException::class);

it('lets a reader capture a correction note but no other origin', function () {
    $reader = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($reader, $realm, RealmRole::ReaderOwn);

    $note = app(NoteCapture::class)->capture($reader, $realm, 'Bas no longer lives in Utrecht.', origin: NoteOrigin::Correction)->note;

    expect($note->origin)->toBe(NoteOrigin::Correction)->and($note->author_id)->toBe($reader->id);
    expect(fn () => app(NoteCapture::class)->capture($reader, $realm, 'A plain note.'))->toThrow(AuthorizationException::class);
});

it('refuses a correction note from a user outside the realm', function () {
    $outsider = User::factory()->create();
    $realm = Realm::factory()->create();

    expect(fn () => app(NoteCapture::class)->capture($outsider, $realm, 'Not mine to correct.', origin: NoteOrigin::Correction))
        ->toThrow(AuthorizationException::class);
});
