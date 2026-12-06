<?php

use App\Imports\ImportBatchStatus;
use App\Imports\ImportDecision;
use App\Imports\ImportMapping;
use App\Imports\ImportProposer;
use App\Imports\ImportReview;
use App\Imports\ProposeImportBatch;
use App\Imports\WriteImportBatch;
use App\Imports\Suggestion\SuggestImportMapping;
use App\Models\ImportBatch;
use App\Models\ImportPreset;
use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->withoutVite();
    Queue::fake([SuggestImportMapping::class]);
    Storage::fake('local');
});

/**
 * A member with the role in the given realm (a fresh one by default), made active.
 */
function importMember(RealmRole $role = RealmRole::Contributor, ?Realm $realm = null): User
{
    $user = User::factory()->create();
    $realm ??= Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    return $user->refresh();
}

/**
 * An uploaded CSV file with the contents.
 */
function importCsv(string $contents, string $name = 'export.csv'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'screen');
    file_put_contents($path, $contents);

    return new UploadedFile($path, $name, null, null, true);
}

/**
 * An uploaded XLSX file with one sheet per name, each holding the same two data rows.
 *
 * @param list<string> $sheets
 */
function importWorkbook(array $sheets): UploadedFile
{
    $spreadsheet = new Spreadsheet();
    $spreadsheet->removeSheetByIndex(0);

    foreach ($sheets as $index => $name) {
        $sheet = $spreadsheet->createSheet($index);
        $sheet->setTitle($name);
        $sheet->fromArray([['Artist', 'Title'], ['Nova', 'Night Signals'], ['Delta Moth', 'Album 4']]);
    }

    $path = tempnam(sys_get_temp_dir(), 'book').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return new UploadedFile($path, 'book.xlsx', null, null, true);
}

it('lists the batches of the active realm with file, preset, status, counts and date, and offers the upload form', function () {
    $user = importMember();
    $realm = Realm::find($user->active_realm_id);
    $preset = ImportPreset::factory()->create(['realm_id' => $realm->id, 'name' => 'Discogs export']);
    ImportBatch::factory()->create(['realm_id' => $realm->id, 'original_name' => 'collection.csv', 'import_preset_id' => $preset->id, 'status' => 'review', 'counts' => ['new' => 4, 'matched' => 2, 'conflict' => 1, 'duplicate' => 0, 'skipped' => 3]]);
    ImportBatch::factory()->create(['original_name' => 'foreign.csv']);

    $this->actingAs($user)->get('/imports')
        ->assertOk()
        ->assertSeeText('collection.csv')
        ->assertSeeText('Discogs export')
        ->assertSeeText('review')
        ->assertSeeText('4 new')
        ->assertDontSeeText('foreign.csv')
        ->assertSee('name="file"', false)
        ->assertSee('name="visibility"', false);
});

it('hides the upload form from readers and answers their upload with 403', function () {
    $contributor = importMember();
    $reader = importMember(RealmRole::ReaderAll, Realm::find($contributor->active_realm_id));

    $this->actingAs($reader)->get('/imports')->assertOk()->assertDontSee('name="file"', false);
    $this->actingAs($reader)->post('/imports', ['file' => importCsv("Artist,Title\nNova,Night\n"), 'visibility' => 'shared'])->assertForbidden();
    expect(ImportBatch::count())->toBe(0);
});

it('uploads a CSV into a batch of the active realm and opens it', function () {
    $user = importMember();

    $response = $this->actingAs($user)->post('/imports', ['file' => importCsv("Artist,Title\nNova,Night\n"), 'visibility' => 'private']);

    $batch = ImportBatch::firstOrFail();
    $response->assertRedirect("/imports/{$batch->id}");
    expect($batch->realm_id)->toBe($user->active_realm_id)->and($batch->visibility->value)->toBe('private')->and($batch->total_rows)->toBe(1);
});

it('asks for the sheet of a workbook with several sheets before the batch is created', function () {
    $user = importMember();

    $this->actingAs($user)->post('/imports', ['file' => importWorkbook(['Records', 'Books']), 'visibility' => 'shared'])->assertRedirect('/imports');
    expect(ImportBatch::count())->toBe(0);

    $this->actingAs($user)->get('/imports')->assertSee('name="sheet"', false)->assertSeeText('Records')->assertSeeText('Books');

    $this->actingAs($user)->post('/imports', ['sheet' => 'Books'])->assertRedirect();
    expect(ImportBatch::firstOrFail()->sheet)->toBe('Books');
    $this->actingAs($user)->get('/imports')->assertDontSee('name="sheet"', false);
});

it('uploads a single-sheet workbook without asking', function () {
    $user = importMember();

    $this->actingAs($user)->post('/imports', ['file' => importWorkbook(['Records']), 'visibility' => 'shared']);

    expect(ImportBatch::firstOrFail()->sheet)->toBe('Records');
});

it('shows an unsupported file as a form error', function () {
    $user = importMember();

    $this->actingAs($user)->from('/imports')->post('/imports', ['file' => importCsv('x', 'notes.txt'), 'visibility' => 'shared'])
        ->assertRedirect('/imports')->assertSessionHasErrors('file');
});

/**
 * The mapping form fields of the record mapping, keyed by the header position of "Artist,Title,release_id".
 *
 * @return array<string, mixed>
 */
function recordMappingFields(): array
{
    return [
        'columns' => [0 => 'Artist.name', 1 => 'Work.title', 2 => 'Work.external_ids'],
        'sources' => [2 => 'discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'constants' => [['type' => 'PART_OF', 'label' => 'Work', 'direction' => 'out', 'fixed_label' => 'Collection', 'fixed_name' => 'My records']],
        'check_labels' => ['Artist'],
    ];
}

/**
 * A batch of the user's realm from a CSV, uploaded through the screen.
 */
function importBatchOf(User $user, string $csv = "Artist,Title,release_id\nNova,Night Signals,100007\nDelta Moth,Album 4,100004\n"): ImportBatch
{
    test()->actingAs($user)->post('/imports', ['file' => importCsv($csv), 'visibility' => 'shared']);

    return ImportBatch::latest('id')->firstOrFail();
}

it('shows the headers, the first rows and the mapping form with choices from the ontology', function () {
    $user = importMember();
    $batch = importBatchOf($user);

    $this->actingAs($user)->get("/imports/{$batch->id}")
        ->assertOk()
        ->assertSeeInOrder(['Artist', 'Title', 'release_id'])
        ->assertSeeText('Night Signals')
        ->assertSee('name="columns[0]"', false)
        ->assertSee('value="Work.title"', false)
        ->assertSee('value="Work.external_ids"', false)
        ->assertSee('name="edges[0][type]"', false)
        ->assertSee('value="MADE"', false)
        ->assertSee('name="constants[0][fixed_name]"', false)
        ->assertSee('name="check_labels[]"', false);
});

it('keeps a batch of another realm and a private batch of another member out of reach', function () {
    $user = importMember();
    $foreign = ImportBatch::factory()->create();
    $other = importMember(RealmRole::Contributor, Realm::find($user->active_realm_id));
    $private = ImportBatch::factory()->create(['realm_id' => $user->active_realm_id, 'uploader_id' => $other->id, 'visibility' => 'private']);
    Storage::disk('local')->put('imports/export.csv', "Artist,Title\nNova,Night\n");

    $this->actingAs($user)->get("/imports/{$foreign->id}")->assertNotFound();
    $this->actingAs($user)->get("/imports/{$private->id}")->assertNotFound();
    $this->actingAs($other)->get("/imports/{$private->id}")->assertOk();
});

it('saves the mapping as a preset and recognises it on a second upload with the same headers', function () {
    $user = importMember();
    $first = importBatchOf($user);

    $this->actingAs($user)->post("/imports/{$first->id}/presets", [...recordMappingFields(), 'preset_name' => 'Discogs export'])->assertRedirect("/imports/{$first->id}");
    $preset = ImportPreset::firstOrFail();
    expect($preset->name)->toBe('Discogs export')
        ->and($preset->mapping['columns'])->toBe(['Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs']);

    $second = importBatchOf($user, "Artist,Title,release_id\nOrbit,Fifth,300\n");

    expect($second->fresh()->import_preset_id)->toBe($preset->id);
    $this->actingAs($user)->get("/imports/{$second->id}")
        ->assertSee('<option value="Artist.name" selected', false)
        ->assertSee('<option value="Work.external_ids" selected', false)
        ->assertSee('value="discogs"', false)
        ->assertSee('value="My records"', false)
        ->assertSee('<option value="MADE" selected', false);
});

it('refuses a preset whose columns the file lacks and an invalid mapping, with the reason', function () {
    $user = importMember();
    $realm = Realm::find($user->active_realm_id);
    $preset = ImportPreset::factory()->create(['realm_id' => $realm->id, 'mapping' => ['columns' => ['Gone' => 'Artist.name', 'Title' => 'Work.title'], 'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']]]]);
    $batch = importBatchOf($user);

    $this->actingAs($user)->from("/imports/{$batch->id}")->post("/imports/{$batch->id}/preset", ['preset_id' => $preset->id])
        ->assertRedirect("/imports/{$batch->id}")->assertSessionHasErrors('preset_id');

    $this->actingAs($user)->from("/imports/{$batch->id}")->post("/imports/{$batch->id}/presets", ['columns' => [0 => 'Artist.name'], 'preset_name' => 'Broken'])
        ->assertSessionHasErrors('mapping');
    expect(ImportPreset::where('name', 'Broken')->exists())->toBeFalse();
});

it('keeps readers from the mapping form and from saving presets', function () {
    $contributor = importMember();
    $batch = importBatchOf($contributor);
    $reader = importMember(RealmRole::ReaderAll, Realm::find($contributor->active_realm_id));

    $this->actingAs($reader)->get("/imports/{$batch->id}")->assertOk()->assertDontSee('name="columns[0]"', false);
    $this->actingAs($reader)->post("/imports/{$batch->id}/presets", [...recordMappingFields(), 'preset_name' => 'x'])->assertForbidden();
});

it('queues the proposals job with the submitted mapping and shows the batch', function () {
    Queue::fake();
    $user = importMember();
    $batch = importBatchOf($user);

    $this->actingAs($user)->post("/imports/{$batch->id}/proposals", recordMappingFields())->assertRedirect("/imports/{$batch->id}");

    Queue::assertPushed(ProposeImportBatch::class, fn (ProposeImportBatch $job) => $job->batchId === $batch->id
        && $job->mapping['columns'] === ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs']
        && $job->mapping['check_labels'] === ['Artist']);
});

it('does not queue an invalid mapping and says why', function () {
    Queue::fake();
    $user = importMember();
    $batch = importBatchOf($user);

    $this->actingAs($user)->from("/imports/{$batch->id}")->post("/imports/{$batch->id}/proposals", ['columns' => [0 => 'Artist.name']])
        ->assertRedirect("/imports/{$batch->id}")->assertSessionHasErrors('mapping');

    Queue::assertNotPushed(ProposeImportBatch::class);
});

it('refuses to propose again while the batch is proposing or being written, and for readers', function (string $status) {
    Queue::fake();
    $user = importMember();
    $batch = importBatchOf($user);
    $batch->update(['status' => $status]);

    $this->actingAs($user)->from("/imports/{$batch->id}")->post("/imports/{$batch->id}/proposals", recordMappingFields())->assertSessionHasErrors('mapping');
    Queue::assertNotPushed(ProposeImportBatch::class);
})->with(['proposing', 'writing', 'done', 'undone']);

it('keeps readers from starting proposals', function () {
    Queue::fake();
    $contributor = importMember();
    $batch = importBatchOf($contributor);
    $reader = importMember(RealmRole::ReaderAll, Realm::find($contributor->active_realm_id));

    $this->actingAs($reader)->post("/imports/{$batch->id}/proposals", recordMappingFields())->assertForbidden();
    Queue::assertNotPushed(ProposeImportBatch::class);
});

it('reports the status and the processed and total rows as JSON', function () {
    $user = importMember();
    $batch = importBatchOf($user);
    $batch->update(['status' => 'proposing', 'processed_rows' => 1, 'proposal_run' => 2]);

    $this->actingAs($user)->getJson("/imports/{$batch->id}/progress")->assertOk()->assertExactJson(['status' => 'proposing', 'processed_rows' => 1, 'total_rows' => 2, 'proposal_run' => 2, 'suggestion' => 'queued']);
    $this->actingAs(importMember())->getJson("/imports/{$batch->id}/progress")->assertNotFound();
});

it('shows the progress of a running batch with the URL the page polls', function () {
    $user = importMember();
    $batch = importBatchOf($user);
    $batch->update(['status' => 'proposing', 'processed_rows' => 1, 'proposal_run' => 4]);

    $this->actingAs($user)->get("/imports/{$batch->id}")
        ->assertSee('data-import-progress', false)
        ->assertSee('data-run="4"', false)
        ->assertSee("data-url=\"".url("/imports/{$batch->id}/progress")."\"", false)
        ->assertSeeText('1 of 2 rows');
});

it('renders a single progress poller when a proposal and a suggestion are both queued', function () {
    $user = importMember();
    $batch = importBatchOf($user);
    $batch->update(['mapping_suggestion_status' => 'queued']);

    $html = $this->actingAs($user)->withSession(['queued' => true])->get("/imports/{$batch->id}")->assertOk()->getContent();

    expect(substr_count($html, 'data-import-progress '))->toBe(1);
});

it('does not offer the mapping form while the batch is proposing', function () {
    $user = importMember();
    $batch = importBatchOf($user);
    $batch->update(['status' => 'proposing']);

    $this->actingAs($user)->get("/imports/{$batch->id}")->assertDontSee('name="columns[0]"', false);
});

/**
 * Propose the batch with the record mapping (artists checked by hand) and leave it in review; the realm already holds two artists named Nova.
 */
function reviewableBatch(User $user, string $csv = "Artist,Title,release_id\nNova,Night Signals,100007\nDelta Moth,Album 4,100004\n", ?string $secondNovaAlias = null): ImportBatch
{
    $batch = importBatchOf($user, $csv);
    test()->graph()->run(
        "CREATE (:Artist {id: \$firstId, realm_id: \$realmId, name: 'Nova'}), (:Artist {id: \$secondId, realm_id: \$realmId, name: 'Nova', aliases: \$aliases})",
        ['realmId' => $batch->realm_id, 'firstId' => "nova-1-{$batch->id}", 'secondId' => "nova-2-{$batch->id}", 'aliases' => $secondNovaAlias === null ? [] : [$secondNovaAlias]],
    );
    test()->mentionBareNodes();
    app(ImportProposer::class)->propose($batch, ImportMapping::fromArray([
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'check_labels' => ['Artist'],
    ]));
    $batch->update(['status' => ImportBatchStatus::Review]);

    return $batch->fresh();
}

it('shows the summary counts, the conflicts with their candidates and the new entities to check', function () {
    $admin = importMember(RealmRole::RealmAdmin);
    $batch = reviewableBatch($admin);

    $this->actingAs($admin)->get("/imports/{$batch->id}/review")
        ->assertOk()
        ->assertSeeText('Conflicts')
        ->assertSeeText('Nova')
        ->assertSee('value="nova-1-'.$batch->id.'"', false)
        ->assertSee('value="nova-2-'.$batch->id.'"', false)
        ->assertSeeText('Keep both')
        ->assertSeeText('Delta Moth')
        ->assertSeeText('Accept')
        ->assertSeeText('Reject')
        ->assertSee('disabled', false);
});

it('records the decisions through the review and enables approval once every conflict is decided', function () {
    $admin = importMember(RealmRole::RealmAdmin);
    $batch = reviewableBatch($admin);
    $item = 'Artist|name:nova';

    $this->actingAs($admin)->post("/imports/{$batch->id}/decisions", ['item' => $item, 'action' => 'pick', 'candidate' => "nova-2-{$batch->id}"])->assertRedirect("/imports/{$batch->id}/review");
    expect($batch->rows()->orderBy('row_number')->first()->decision)->toBe([$item => ['action' => 'pick', 'candidate' => "nova-2-{$batch->id}"]]);

    $page = $this->actingAs($admin)->get("/imports/{$batch->id}/review")->assertOk();
    expect($page->getContent())->not->toContain('<button class="button button--primary" type="submit" disabled');

    $this->actingAs($admin)->post("/imports/{$batch->id}/decisions", ['item' => 'Artist|name:delta moth', 'action' => 'reject'])->assertRedirect();
    expect($batch->rows()->orderBy('row_number')->get()->last()->decision)->toBe(['Artist|name:delta moth' => ['action' => 'reject']]);
});

it('refuses a decision that does not fit and says why', function () {
    $admin = importMember(RealmRole::RealmAdmin);
    $batch = reviewableBatch($admin);

    $this->actingAs($admin)->from("/imports/{$batch->id}/review")->post("/imports/{$batch->id}/decisions", ['item' => 'Artist|name:nova', 'action' => 'accept'])
        ->assertRedirect("/imports/{$batch->id}/review")->assertSessionHasErrors('review');
});

it('approves the batch and queues the write once every conflict is decided', function () {
    Queue::fake();
    $admin = importMember(RealmRole::RealmAdmin);
    $batch = reviewableBatch($admin);

    $this->actingAs($admin)->from("/imports/{$batch->id}/review")->post("/imports/{$batch->id}/approval")->assertSessionHasErrors('review');
    Queue::assertNotPushed(ProposeImportBatch::class);

    $this->actingAs($admin)->post("/imports/{$batch->id}/decisions", ['item' => 'Artist|name:nova', 'action' => 'keep_both']);
    $this->actingAs($admin)->post("/imports/{$batch->id}/approval")->assertRedirect("/imports/{$batch->id}");

    Queue::assertPushed(WriteImportBatch::class, fn (WriteImportBatch $job) => $job->batchId === $batch->id);
    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Writing);
});

it('lets contributors see only the summary and refuses their decisions and approval', function () {
    Queue::fake();
    $admin = importMember(RealmRole::RealmAdmin);
    $batch = reviewableBatch($admin);
    $contributor = importMember(RealmRole::Contributor, Realm::find($admin->active_realm_id));

    $this->actingAs($contributor)->get("/imports/{$batch->id}/review")
        ->assertOk()
        ->assertSeeText('3 new, 0 matched, 1 in conflict')
        ->assertDontSee('name="action"', false)
        ->assertDontSeeText('Approve');
    $this->actingAs($contributor)->post("/imports/{$batch->id}/decisions", ['item' => 'Artist|name:nova', 'action' => 'keep_both'])->assertForbidden();
    $this->actingAs($contributor)->post("/imports/{$batch->id}/approval")->assertForbidden();
    Queue::assertNotPushed(ProposeImportBatch::class);
});

it('links the batch page to the review once there is something to review', function () {
    $admin = importMember(RealmRole::RealmAdmin);
    $batch = reviewableBatch($admin);

    $this->actingAs($admin)->get("/imports/{$batch->id}")->assertSee("/imports/{$batch->id}/review", false);
});

/**
 * Write the reviewed batch into the graph by running its job and return it.
 */
function writtenBatch(User $admin): ImportBatch
{
    $batch = reviewableBatch($admin);
    app(ImportReview::class)->decide($admin, $batch, 'Artist|name:nova', ImportDecision::keepBoth());
    app(ImportReview::class)->approve($admin, $batch);

    return $batch->fresh();
}

it('offers undo for a done batch to realm admins through a confirmation page and undoes it', function () {
    $admin = importMember(RealmRole::RealmAdmin);
    $batch = writtenBatch($admin);
    expect($batch->status)->toBe(ImportBatchStatus::Done);

    $this->actingAs($admin)->get("/imports/{$batch->id}")->assertSee("/imports/{$batch->id}/undo", false);
    $this->actingAs($admin)->get("/imports/{$batch->id}/undo")->assertOk()->assertSeeText('export.csv')->assertSee('method="POST"', false)->assertSee('name="_method" value="DELETE"', false);

    $this->actingAs($admin)->delete("/imports/{$batch->id}/undo")->assertRedirect("/imports/{$batch->id}");

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Undone);
    $this->actingAs($admin)->get("/imports/{$batch->id}")->assertSeeText('Import undone.')->assertDontSee("/imports/{$batch->id}/undo", false);
});

it('keeps undo from contributors and from batches that are not done', function () {
    $admin = importMember(RealmRole::RealmAdmin);
    $batch = writtenBatch($admin);
    $contributor = importMember(RealmRole::Contributor, Realm::find($admin->active_realm_id));
    $review = reviewableBatch($admin);

    $this->actingAs($contributor)->get("/imports/{$batch->id}")->assertDontSee("/imports/{$batch->id}/undo", false);
    $this->actingAs($contributor)->get("/imports/{$batch->id}/undo")->assertForbidden();
    $this->actingAs($contributor)->delete("/imports/{$batch->id}/undo")->assertForbidden();
    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Done);

    $this->actingAs($admin)->from("/imports/{$review->id}")->delete("/imports/{$review->id}/undo")->assertSessionHasErrors('undo');
});

it('seeds the existing artists of two batches in one realm under different node ids', function () {
    $admin = importMember(RealmRole::RealmAdmin);
    $first = reviewableBatch($admin);
    $second = reviewableBatch($admin);

    $ids = collect(test()->graph()->run('MATCH (a:Artist {realm_id: $realmId, name: "Nova"}) RETURN a.id AS id', ['realmId' => $first->realm_id]))->map(fn ($row) => $row->get('id'));

    expect($second->realm_id)->toBe($first->realm_id)->and($ids)->toHaveCount(4)->and($ids->unique())->toHaveCount(4);
});

it('shows Import in the navigation to contributors and up, not to readers', function () {
    $contributor = importMember();
    $reader = importMember(RealmRole::ReaderAll, Realm::find($contributor->active_realm_id));

    $this->actingAs($contributor)->get('/imports')->assertSee('href="'.url('/imports').'"', false);
    $this->actingAs($reader)->get('/')->assertDontSee('href="'.url('/imports').'"', false);
    $this->actingAs($contributor)->get('/')->assertSee('href="'.url('/imports').'"', false);
});

it('refuses to apply a preset to a batch that is not waiting for a mapping', function () {
    $admin = importMember(RealmRole::RealmAdmin);
    $batch = writtenBatch($admin);
    $preset = ImportPreset::create(['realm_id' => $batch->realm_id, 'name' => 'Late', 'mapping' => ['columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title'], 'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']]], 'creator_id' => $admin->id]);
    $updatedAt = $batch->updated_at;

    $this->travel(1)->minutes();
    $this->actingAs($admin)->post("/imports/{$batch->id}/preset", ['preset_id' => $preset->id])->assertSessionHasErrors('preset_id');

    expect($batch->fresh()->import_preset_id)->not->toBe($preset->id)->and($batch->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
});

it('drops a workbook waiting for its sheet once the user works in another realm', function () {
    $user = importMember();
    $this->actingAs($user)->post('/imports', ['file' => importWorkbook(['Records', 'Books']), 'visibility' => 'shared']);
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $other, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($user, $other);

    $this->actingAs($user->refresh())->get('/imports')->assertDontSee('name="sheet"', false)->assertSee('name="file"', false);
    $this->actingAs($user)->post('/imports', ['sheet' => 'Books'])->assertSessionHasErrors('file');

    expect(ImportBatch::count())->toBe(0);
});

it('shows the upload form next to the sheet question and drops the waiting workbook when a new file is posted', function () {
    $user = importMember();
    $this->actingAs($user)->post('/imports', ['file' => importWorkbook(['Records', 'Books']), 'visibility' => 'shared']);

    $this->actingAs($user)->get('/imports')->assertSee('name="sheet"', false)->assertSee('name="file"', false);
    expect(Storage::disk('local')->files('imports/pending'))->toHaveCount(1);

    $this->actingAs($user)->post('/imports', ['file' => importCsv("Artist,Title\nNova,Night Signals\n"), 'visibility' => 'shared'])->assertRedirect();

    expect(ImportBatch::count())->toBe(1)
        ->and(Storage::disk('local')->files('imports/pending'))->toBeEmpty();
    $this->actingAs($user)->get('/imports')->assertDontSee('name="sheet"', false);
});

it('names every pick, accept and reject button after its candidate or item and shows which candidate was picked', function () {
    $admin = importMember(RealmRole::RealmAdmin);
    $batch = reviewableBatch($admin, secondNovaAlias: 'Nova Prime');

    $page = $this->actingAs($admin)->get("/imports/{$batch->id}/review")->assertOk();
    $page->assertSee('aria-label="Pick Nova (Nova Prime) for Nova"', false)
        ->assertSee('aria-label="Pick Nova for Nova"', false)
        ->assertSee('aria-label="Accept Delta Moth"', false)
        ->assertSee('aria-label="Reject Delta Moth"', false);

    $this->actingAs($admin)->post("/imports/{$batch->id}/decisions", ['item' => 'Artist|name:nova', 'action' => 'pick', 'candidate' => "nova-2-{$batch->id}"]);

    $this->actingAs($admin)->get("/imports/{$batch->id}/review")->assertSeeText('Decided: pick, Nova (Nova Prime)');
});

it('shows the mapping a batch was proposed with and lets a preset applied afterwards win', function () {
    $user = importMember();
    $batch = importBatchOf($user);
    $this->actingAs($user)->post("/imports/{$batch->id}/presets", [...recordMappingFields(), 'preset_name' => 'Other'])->assertRedirect();
    $preset = ImportPreset::firstOrFail();
    $preset->update(['mapping' => [...$preset->mapping, 'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title']]]);
    $batch->update(['status' => 'review', 'mapping' => $preset->fresh()->mapping, 'import_preset_id' => null]);
    $batch->update(['mapping' => [...$batch->mapping, 'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs']]]);

    $this->actingAs($user)->get("/imports/{$batch->id}")->assertSee('<option value="Work.external_ids" selected', false);

    $this->actingAs($user)->post("/imports/{$batch->id}/preset", ['preset_id' => $preset->id])->assertRedirect();

    $this->actingAs($user)->get("/imports/{$batch->id}")->assertDontSee('<option value="Work.external_ids" selected', false);
});

it('reports a missing file, not a missing sheet, when the upload form is posted without a file while a workbook waits', function () {
    $user = importMember();
    $this->actingAs($user)->post('/imports', ['file' => importWorkbook(['Records', 'Books']), 'visibility' => 'shared']);

    $this->actingAs($user)->post('/imports', ['visibility' => 'shared'])->assertSessionHasErrors('file')->assertSessionDoesntHaveErrors('sheet');

    expect(Storage::disk('local')->files('imports/pending'))->toHaveCount(1);
});

it('lists only structured batches and links to the Word import pages', function () {
    $user = importMember();
    $realm = Realm::find($user->active_realm_id);
    ImportBatch::factory()->create(['realm_id' => $realm->id, 'original_name' => 'collection.csv']);
    ImportBatch::factory()->create(['realm_id' => $realm->id, 'original_name' => 'minutes.docx', 'kind' => 'word']);

    $this->actingAs($user)->get('/imports')
        ->assertOk()
        ->assertSeeText('collection.csv')
        ->assertDontSeeText('minutes.docx')
        ->assertSee('href="'.route('imports.word.index').'"', false);
});

it('answers 404 when a Word batch is opened on the structured batch page', function () {
    $user = importMember();
    $batch = ImportBatch::factory()->create(['realm_id' => $user->active_realm_id, 'kind' => 'word']);

    $this->actingAs($user)->get(route('imports.show', $batch))->assertNotFound();
});

it('answers 404 when a structured batch route is used on a Word batch, so a Word batch is never undone without withdrawing its notes', function (string $method, string $suffix) {
    $admin = importMember(RealmRole::RealmAdmin);
    $batch = ImportBatch::factory()->create(['realm_id' => $admin->active_realm_id, 'kind' => 'word', 'status' => ImportBatchStatus::Done]);

    $this->actingAs($admin)->call($method, "/imports/{$batch->id}{$suffix}")->assertNotFound();

    expect($batch->refresh()->status)->toBe(ImportBatchStatus::Done);
})->with([
    'undo confirmation' => ['GET', '/undo'],
    'undo' => ['DELETE', '/undo'],
    'progress' => ['GET', '/progress'],
    'review' => ['GET', '/review'],
    'approval' => ['POST', '/approval'],
    'proposals' => ['POST', '/proposals'],
]);

it('renders the mapping rows from templates with the allowed endpoints and the source field only for external ids', function () {
    $user = importMember();
    $batch = importBatchOf($user);

    $this->actingAs($user)->get("/imports/{$batch->id}")
        ->assertOk()
        ->assertSee('data-mapping-rows', false)
        ->assertSee('data-row-template="edges"', false)
        ->assertSee('data-row-template="constants"', false)
        ->assertSee('name="edges[__INDEX__][type]"', false)
        ->assertSee('data-node-picker', false)
        ->assertSee('&quot;MADE&quot;:[[&quot;Artist&quot;,&quot;Work&quot;]', false)
        ->assertSee('data-source-field hidden', false);
});

it('shows a mapping error at its row', function () {
    $user = importMember();
    $batch = importBatchOf($user);

    $this->actingAs($user)->from("/imports/{$batch->id}")->followingRedirects()->post("/imports/{$batch->id}/proposals", [
        'columns' => [0 => 'Artist.name', 2 => 'Work.external_ids'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => '']],
    ])->assertSeeText('Choose a source for release_id.')->assertSeeText('Edge row 1 needs a from kind');
});
