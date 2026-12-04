<?php

use App\Eval\EvalFixtureLoader;
use App\Models\Note;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

/**
 * Decode the fixture notes the loader reads.
 *
 * @return list<array<string, mixed>>
 */
function fixtureNotes(): array
{
    return json_decode(file_get_contents(base_path(EvalFixtureLoader::DEFAULT_PATH)), true, flags: JSON_THROW_ON_ERROR);
}

it('creates the Eval realm and inserts every fixture note as written by the owner', function () {
    $owner = User::factory()->globalAdmin()->create();

    $realm = app(EvalFixtureLoader::class)->load($owner);

    expect($realm->name)->toBe(EvalFixtureLoader::REALM_NAME)
        ->and(Note::where('realm_id', $realm->id)->count())->toBe(count(fixtureNotes()));

    foreach (fixtureNotes() as $fixture) {
        $note = Note::findOrFail($fixture['id']);

        expect($note->realm_id)->toBe($realm->id)
            ->and($note->author_id)->toBe($owner->id)
            ->and($note->text)->toBe($fixture['text'])
            ->and($note->visibility->value)->toBe($fixture['visibility'])
            ->and($note->origin)->toBe(NoteOrigin::Capture)
            ->and($note->created_at->equalTo(Carbon::parse($fixture['created_at'])))->toBeTrue("{$fixture['id']} lost its created_at");
    }
});

it('creates no duplicate realm, membership or notes when loaded twice', function () {
    $owner = User::factory()->globalAdmin()->create();
    $loader = app(EvalFixtureLoader::class);

    $first = $loader->load($owner);
    $second = $loader->load($owner);

    expect($second->id)->toBe($first->id)
        ->and(Realm::where('name', EvalFixtureLoader::REALM_NAME)->count())->toBe(1)
        ->and(RealmMembership::where('realm_id', $first->id)->count())->toBe(1)
        ->and(Note::count())->toBe(count(fixtureNotes()));
});

it('inserts only the fixture notes that are missing', function () {
    $owner = User::factory()->globalAdmin()->create();
    $loader = app(EvalFixtureLoader::class);
    $realm = $loader->load($owner);
    $missingId = fixtureNotes()[0]['id'];
    DB::table('notes')->where('id', $missingId)->delete();

    $loader->load($owner);

    expect(Note::where('realm_id', $realm->id)->count())->toBe(count(fixtureNotes()))
        ->and(Note::whereKey($missingId)->exists())->toBeTrue();
});

it('makes the owner realm admin of an existing Eval realm they are not a member of', function () {
    $realm = Realm::factory()->create(['name' => EvalFixtureLoader::REALM_NAME]);
    $owner = User::factory()->globalAdmin()->create();

    $loaded = app(EvalFixtureLoader::class)->load($owner);

    expect($loaded->id)->toBe($realm->id)
        ->and(RealmMembership::where('realm_id', $realm->id)->where('user_id', $owner->id)->sole()->role)->toBe(RealmRole::RealmAdmin)
        ->and(Note::where('realm_id', $realm->id)->count())->toBe(count(fixtureNotes()));
});

it('refuses an owner who is not a global admin, also when the Eval realm exists', function () {
    Realm::factory()->create(['name' => EvalFixtureLoader::REALM_NAME]);
    $user = User::factory()->create();

    expect(fn () => app(EvalFixtureLoader::class)->load($user))->toThrow(AuthorizationException::class)
        ->and(Note::count())->toBe(0)
        ->and(RealmMembership::count())->toBe(0);
});

it('refuses a fixture with an unknown author key before inserting anything', function () {
    $path = 'storage/framework/testing/eval-fixture-unknown-author.json';
    $notes = fixtureNotes();
    $notes[1]['author'] = 'mara';
    File::ensureDirectoryExists(dirname(base_path($path)));
    File::put(base_path($path), json_encode($notes));
    $owner = User::factory()->globalAdmin()->create();

    try {
        expect(fn () => app(EvalFixtureLoader::class)->load($owner, $path))->toThrow(InvalidArgumentException::class, 'mara')
            ->and(Note::count())->toBe(0)
            ->and(Realm::count())->toBe(0);
    } finally {
        File::delete(base_path($path));
    }
});

it('refuses a fixture note id that already exists in another realm instead of skipping it', function () {
    $owner = User::factory()->globalAdmin()->create();
    $loader = app(EvalFixtureLoader::class);
    $old = $loader->load($owner);
    $old->update(['name' => 'Eval old']);

    expect(fn () => $loader->load($owner))->toThrow(InvalidArgumentException::class, fixtureNotes()[0]['id'])
        ->and(Realm::where('name', EvalFixtureLoader::REALM_NAME)->exists())->toBeFalse();
});

it('refuses an existing Eval realm that holds a note not in the fixture, without inserting or adding membership', function () {
    $realm = Realm::factory()->create(['name' => EvalFixtureLoader::REALM_NAME]);
    $foreign = Note::factory()->create(['realm_id' => $realm->id]);
    $owner = User::factory()->globalAdmin()->create();

    expect(fn () => app(EvalFixtureLoader::class)->load($owner))->toThrow(InvalidArgumentException::class, $foreign->id)
        ->and(Note::count())->toBe(1)
        ->and(RealmMembership::where('user_id', $owner->id)->exists())->toBeFalse();
});
