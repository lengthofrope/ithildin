<?php

use App\Graph\GraphRebuilder;
use App\Graph\ManualEntry;
use App\Imports\Word\WordImport;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../../Fixtures/word/docx-fixture.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->admin = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $this->realm, RealmRole::RealmAdmin);
});

/**
 * The names of the Person nodes of the realm, sorted.
 *
 * @return list<string>
 */
function personNames(int $realmId): array
{
    $names = collect(test()->graph()->run('MATCH (p:Person {realm_id: $r}) RETURN p.name AS name', ['r' => $realmId]))->map(fn ($row) => $row->get('name'))->all();
    sort($names);

    return $names;
}

it('does not replay the facts of withdrawn notes', function () {
    $kept = app(ManualEntry::class)->addPerson($this->admin, $this->realm, 'Anna');
    $withdrawn = app(ManualEntry::class)->addPerson($this->admin, $this->realm, 'Bob');
    App\Models\Note::query()->whereKey($withdrawn->note_id)->update(['withdrawn_at' => now()]);

    $counts = app(GraphRebuilder::class)->rebuild($this->realm);

    expect(personNames($this->realm->id))->toBe(['Anna'])
        ->and($counts['facts'])->toBe(1)
        ->and($kept->note_id)->not->toBe($withdrawn->note_id);
});

it('rebuilds a realm that holds a word batch without replaying its rows', function () {
    Queue::fake();
    app(ManualEntry::class)->addPerson($this->admin, $this->realm, 'Anna');
    $upload = new UploadedFile(docxFixture([['paragraph', 'Anna lives in Utrecht.']]), 'a.docx', null, null, true);
    app(WordImport::class)->import($this->admin, $this->realm, [$upload], NoteVisibility::Shared);

    $counts = app(GraphRebuilder::class)->rebuild($this->realm);

    expect($counts)->toBe(['facts' => 1, 'rows' => 0, 'enrichments' => 0, 'amendments' => 0])
        ->and(personNames($this->realm->id))->toBe(['Anna']);
});
