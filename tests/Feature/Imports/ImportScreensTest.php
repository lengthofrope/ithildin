<?php

use App\Models\ImportBatch;
use App\Models\ImportPreset;
use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->withoutVite();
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
