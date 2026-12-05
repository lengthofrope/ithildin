<?php

use App\Graph\ManualEntry;
use App\Imports\ImportBatches;
use App\Imports\ImportBatchOwner;
use App\Imports\ImportMapping;
use App\Imports\ImportProposer;
use App\Imports\ImportReview;
use App\Imports\ImportUndo;
use App\Imports\InvalidImportMapping;
use App\Imports\ProposeImportBatch;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->withoutVite();
    Storage::fake('local');
    $this->user = User::factory()->create(['is_global_admin' => true]);
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->user, $this->realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($this->user, $this->realm);
    $this->user->refresh();
    $this->basId = ownerPerson($this->user, $this->realm, 'Bas');
});

/**
 * Create a shared person through manual entry and return its node id.
 */
function ownerPerson(User $user, Realm $realm, string $name): string
{
    app(ManualEntry::class)->addFact($user, $realm, ['label' => 'Person', 'name' => $name], 'PARTNER_OF', ['label' => 'Person', 'name' => $name.' friend'], NoteVisibility::Shared);

    return test()->graph()->run('MATCH (p:Person {name: $name}) RETURN p.id AS id', ['name' => $name])->first()->get('id');
}

/**
 * A mapping of an Artist and a Work column joined by MADE.
 *
 * @return array<string, mixed>
 */
function ownerMapping(): array
{
    return ['columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title'], 'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']]];
}

/**
 * Upload a CSV of the titles as a batch with the owner columns as given.
 *
 * @param array<string, string|null> $owner
 */
function ownedBatch(User $user, Realm $realm, array $owner, string $csv = "Artist,Title\nNova,Night Signals\nDelta Moth,Album 4\n"): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'owner');
    file_put_contents($path, $csv);
    $batch = app(ImportBatches::class)->upload($user, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);
    $batch->update($owner);

    return $batch->fresh();
}

it('proposes the owner edge from the existing person to every row item and creates no person', function () {
    $batch = ownedBatch($this->user, $this->realm, ['owner_node_id' => $this->basId, 'owner_relation' => 'OWNS', 'owner_label' => 'Work']);

    app(ImportProposer::class)->propose($batch, ImportMapping::fromArray(ownerMapping()));

    foreach ($batch->rows as $row) {
        $work = collect($row->proposal['nodes'])->firstWhere('label', 'Work');
        $person = collect($row->proposal['nodes'])->firstWhere('label', 'Person');

        expect($person)->toMatchArray(['id' => $this->basId, 'match' => 'matched', 'create_only' => true])
            ->and(collect($row->proposal['edges'])->last())->toBe(['type' => 'OWNS', 'from' => $this->basId, 'to' => $work['id']]);
    }
});

it('proposes no owner edge without an owner', function () {
    $batch = ownedBatch($this->user, $this->realm, []);

    app(ImportProposer::class)->propose($batch, ImportMapping::fromArray(ownerMapping()));

    expect(collect($batch->rows()->first()->proposal['edges'])->pluck('type')->all())->toBe(['MADE'])
        ->and(collect($batch->rows()->first()->proposal['nodes'])->pluck('label')->all())->not->toContain('Person');
});

it('fails the proposal when the owner kind is not a mapped kind', function () {
    $batch = ownedBatch($this->user, $this->realm, ['owner_node_id' => $this->basId, 'owner_relation' => 'OWNS', 'owner_label' => 'Collection']);

    expect(fn () => app(ImportProposer::class)->propose($batch, ImportMapping::fromArray(ownerMapping())))->toThrow(InvalidImportMapping::class, 'Collection');
});

it('writes the owner edges, and undoing the batch removes them and keeps the person', function () {
    $batch = ownedBatch($this->user, $this->realm, ['owner_node_id' => $this->basId, 'owner_relation' => 'OWNS', 'owner_label' => 'Work']);
    ProposeImportBatch::dispatch($batch->id, ImportMapping::fromArray(ownerMapping())->toArray());
    app(ImportReview::class)->approve($this->user, $batch->fresh());

    $owned = fn () => $this->graph()->run('MATCH (:Person {id: $id})-[r:OWNS]->(w:Work) RETURN count(r) AS n', ['id' => $this->basId])->first()->get('n');
    $people = fn () => $this->graph()->run('MATCH (p:Person {name: "Bas"}) RETURN count(p) AS n')->first()->get('n');

    expect($owned())->toBe(2)->and($people())->toBe(1);

    app(ImportUndo::class)->undo($this->user, $batch->fresh());

    expect($owned())->toBe(0)->and($people())->toBe(1);
});

/**
 * The owner choice of the mapping form as submitted.
 *
 * @param array<string, string> $owner
 *
 * @return array<string, mixed>
 */
function ownerFields(array $owner): array
{
    return ['columns' => [0 => 'Artist.name', 1 => 'Work.title'], 'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']], ...$owner];
}

it('saves the owner on the batch when the proposals start', function () {
    Queue::fake();
    $batch = ownedBatch($this->user, $this->realm, []);

    $this->actingAs($this->user)->post("/imports/{$batch->id}/proposals", ownerFields(['owner_node_id' => $this->basId, 'owner_relation' => 'OWNS', 'owner_label' => 'Work']))
        ->assertSessionHasNoErrors();

    expect($batch->fresh())->owner_node_id->toBe($this->basId)->owner_relation->toBe('OWNS')->owner_label->toBe('Work');
    Queue::assertPushed(ProposeImportBatch::class);
});

it('clears the owner when none is chosen', function () {
    Queue::fake();
    $batch = ownedBatch($this->user, $this->realm, ['owner_node_id' => $this->basId, 'owner_relation' => 'OWNS', 'owner_label' => 'Work']);

    $this->actingAs($this->user)->post("/imports/{$batch->id}/proposals", ownerFields([]))->assertSessionHasNoErrors();

    expect($batch->fresh())->owner_node_id->toBeNull()->owner_relation->toBeNull()->owner_label->toBeNull();
});

it('takes a person without a relation and kind, the preselected default, as no owner', function () {
    Queue::fake();
    $batch = ownedBatch($this->user, $this->realm, []);

    $this->actingAs($this->user)->post("/imports/{$batch->id}/proposals", ownerFields(['owner_node_id' => $this->basId]))->assertSessionHasNoErrors();

    expect($batch->fresh()->owner_node_id)->toBeNull();
    Queue::assertPushed(ProposeImportBatch::class);
});

it('refuses an owner whose relation does not start at a person or allow the kind', function (string $case) {
    Queue::fake();
    $batch = ownedBatch($this->user, $this->realm, []);
    $bas = $this->basId;
    $owner = match ($case) {
        'relation not from Person' => ['owner_node_id' => $bas, 'owner_relation' => 'PART_OF', 'owner_label' => 'Work'],
        'kind not allowed' => ['owner_node_id' => $bas, 'owner_relation' => 'OWNS', 'owner_label' => 'Place'],
        'kind not mapped' => ['owner_node_id' => $bas, 'owner_relation' => 'OWNS', 'owner_label' => 'Collection'],
        'no person' => ['owner_relation' => 'OWNS', 'owner_label' => 'Work'],
        'no relation' => ['owner_node_id' => $bas, 'owner_label' => 'Work'],
        'unknown person' => ['owner_node_id' => 'nothing', 'owner_relation' => 'OWNS', 'owner_label' => 'Work'],
    };

    $this->actingAs($this->user)->post("/imports/{$batch->id}/proposals", ownerFields($owner))->assertSessionHasErrors('mapping');

    Queue::assertNothingPushed();
    expect($batch->fresh()->owner_node_id)->toBeNull();
})->with(['relation not from Person', 'kind not allowed', 'kind not mapped', 'no person', 'no relation', 'unknown person']);

it('defaults the owner person to the linked person of the uploader and offers the relation and kind', function () {
    RealmMembership::where('user_id', $this->user->id)->where('realm_id', $this->realm->id)->update(['person_node_id' => $this->basId]);
    $batch = ownedBatch($this->user, $this->realm, []);

    $this->actingAs($this->user)->get("/imports/{$batch->id}")->assertOk()
        ->assertSeeText('Whose data is this?')
        ->assertSee('name="owner_node_id"', false)
        ->assertSee('value="'.$this->basId.'"', false)
        ->assertSee('name="owner_relation"', false)
        ->assertSee('name="owner_label"', false);
});

it('shows the saved owner instead of the default and none without a link', function () {
    $other = ownerPerson($this->user, $this->realm, 'Eva');
    $batch = ownedBatch($this->user, $this->realm, ['owner_node_id' => $other, 'owner_relation' => 'OWNS', 'owner_label' => 'Work']);

    $this->actingAs($this->user)->get("/imports/{$batch->id}")->assertOk()->assertSee('value="'.$other.'"', false)->assertSee('value="Eva"', false);

    $fresh = ownedBatch($this->user, $this->realm, []);
    $this->actingAs($this->user)->get("/imports/{$fresh->id}")->assertOk()->assertDontSee('value="'.$this->basId.'"', false);
});

it('reads the owner of a batch only when all three columns are set', function () {
    expect(ImportBatchOwner::fromBatch(new ImportBatch(['owner_node_id' => 'x'])))->toBeNull()
        ->and(ImportBatchOwner::fromBatch(new ImportBatch(['owner_node_id' => 'x', 'owner_relation' => 'OWNS', 'owner_label' => 'Work'])))->toBeInstanceOf(ImportBatchOwner::class);
});
