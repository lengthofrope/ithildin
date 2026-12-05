<?php

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use App\Retrieval\NoteFulltextSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * The definition of the notes fulltext index, or null when it does not exist.
 */
function notesFulltextIndex(): ?string
{
    return DB::table('pg_indexes')->where('tablename', 'notes')->where('indexname', 'notes_text_fulltext_index')->value('indexdef');
}

it('has a GIN index on the simple tsvector of the note text and leaves the notes columns alone', function () {
    expect(notesFulltextIndex())->toContain('USING gin')->toContain("to_tsvector('simple'::regconfig, text)")
        ->and(DB::getSchemaBuilder()->getColumnListing('notes'))->not->toContain('text_tsv');
});

it('drops the index when the migration is rolled back', function () {
    $migration = require database_path('migrations/2026_12_05_902000_add_fulltext_index_to_notes.php');
    $columns = DB::getSchemaBuilder()->getColumnListing('notes');

    $migration->down();

    expect(notesFulltextIndex())->toBeNull()
        ->and(DB::getSchemaBuilder()->getColumnListing('notes'))->toBe($columns);

    $migration->up();
});

/**
 * Shared notes of one contributor in a fresh realm, in the given order, with the realm and the contributor.
 *
 * @return array{user: User, realm: Realm, notes: list<Note>}
 */
function fulltextScene(string ...$texts): array
{
    $realm = Realm::factory()->create();
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);
    $notes = array_map(fn (string $text): Note => Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id, 'text' => $text]), $texts);

    return ['user' => $user, 'realm' => $realm, 'notes' => $notes];
}

it('ranks the notes containing the words by ts_rank, best first, and leaves out notes without them', function () {
    ['user' => $user, 'realm' => $realm, 'notes' => [$once, $twice, $none]] = fulltextScene(
        'Anna gave me a record by Miles Davis',
        'Miles Davis again: Anna loves Miles Davis',
        'The garden needs water',
    );

    expect(app(NoteFulltextSearch::class)->search($user, $realm, 'miles davis', 5))->toBe([$twice->id, $once->id]);
});

it('reads the text as a web search query, so a quoted phrase must match in order', function () {
    ['user' => $user, 'realm' => $realm, 'notes' => [$phrase]] = fulltextScene('Kind of Blue by Miles Davis', 'Davis met Miles');

    expect(app(NoteFulltextSearch::class)->search($user, $realm, '"miles davis"', 5))->toBe([$phrase->id]);
});

it('returns at most k notes and nothing for a text without words', function () {
    ['user' => $user, 'realm' => $realm] = fulltextScene('Utrecht one', 'Utrecht two', 'Utrecht three');

    expect(app(NoteFulltextSearch::class)->search($user, $realm, 'utrecht', 2))->toHaveCount(2)
        ->and(app(NoteFulltextSearch::class)->search($user, $realm, ' ?! ', 5))->toBe([]);
});

it('takes k from the retrieval configuration when none is given', function () {
    config()->set('ithildin.retrieval.top_k', 1);
    ['user' => $user, 'realm' => $realm] = fulltextScene('Utrecht one', 'Utrecht two');

    expect(app(NoteFulltextSearch::class)->search($user, $realm, 'utrecht'))->toHaveCount(1);
});

it('finds only the notes the permission filter allows', function (?RealmRole $role, bool $globalAdmin, array $visible) {
    ['user' => $user, 'realm' => $realm, 'notes' => $notes] = roleMatrixScene($role, $globalAdmin);
    $withdrawn = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id, 'text' => 'Probe word']);
    Note::query()->whereKey($withdrawn->id)->update(['withdrawn_at' => now()]);
    foreach ($notes as $note) {
        DB::table('notes')->where('id', $note->id)->update(['text' => 'Probe word']);
    }

    $ids = app(NoteFulltextSearch::class)->search($user, $realm, 'probe', 10);

    expect(roleMatrixKinds($notes, $ids))->toBe(collect($visible)->sort()->values()->all());
})->with('role matrix');
