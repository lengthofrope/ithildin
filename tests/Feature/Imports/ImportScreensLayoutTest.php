<?php

use App\Imports\Suggestion\SuggestImportMapping;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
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
    Queue::fake([SuggestImportMapping::class]);
    Storage::fake('local');
});

/**
 * A contributor in a fresh realm, made active.
 */
function layoutMember(): User
{
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    return $user->refresh();
}

/**
 * A batch of three columns uploaded through the screen.
 */
function layoutBatch(User $user): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'layout');
    file_put_contents($path, "Artist,Title,release_id\nNova,Night Signals,100007\n");
    test()->actingAs($user)->post('/imports', ['file' => new UploadedFile($path, 'export.csv', null, null, true), 'visibility' => 'shared']);

    return ImportBatch::latest('id')->firstOrFail();
}

it('renders the import index in the page layout with the upload as a card and an explanatory empty state', function () {
    $this->actingAs(layoutMember())->get('/imports')
        ->assertOk()
        ->assertSee('class="page', false)
        ->assertSee('graph__form-card', false)
        ->assertSeeText('Files you upload appear here');
});

it('lists the batches as a table with file, status, date and counts', function () {
    $user = layoutMember();
    ImportBatch::factory()->create(['realm_id' => $user->active_realm_id, 'original_name' => 'collection.csv', 'status' => 'review', 'counts' => ['new' => 4, 'matched' => 2, 'conflict' => 1, 'duplicate' => 0, 'skipped' => 3]]);

    $this->actingAs($user)->get('/imports')
        ->assertOk()
        ->assertSee('imports__batch-table', false)
        ->assertSeeInOrder(['File', 'Status', 'Date', 'Counts', 'collection.csv'])
        ->assertDontSeeText('Files you upload appear here');
});

it('renders the column mapping as a table with one row per column', function () {
    $user = layoutMember();
    $batch = layoutBatch($user);

    $html = $this->actingAs($user)->get("/imports/{$batch->id}")->assertOk()->getContent();

    expect(substr_count($html, 'data-column-row'))->toBe(3)
        ->and($html)->toContain('imports__columns')
        ->and($html)->toContain('name="columns[2]"')
        ->and($html)->toContain('name="sources[2]"');
});

it('puts each edge, fixed node and owner control in a field with its label', function () {
    $user = layoutMember();
    $batch = layoutBatch($user);

    $html = $this->actingAs($user)->get("/imports/{$batch->id}")->assertOk()->getContent();

    expect($html)->toContain('<div class="field">')
        ->and(substr_count($html, 'imports__row'))->toBeGreaterThanOrEqual(3)
        ->and($html)->toContain('imports__checks');
});

it('shows the counters of a reviewed batch as stat tiles', function () {
    $user = layoutMember();
    $batch = ImportBatch::factory()->create(['realm_id' => $user->active_realm_id, 'uploader_id' => $user->id, 'status' => 'review', 'counts' => ['new' => 4, 'matched' => 2, 'conflict' => 1, 'duplicate' => 0, 'skipped' => 3]]);
    Storage::disk('local')->put($batch->path ?? 'imports/export.csv', "Artist,Title\nNova,Night\n");

    $this->actingAs($user)->get("/imports/{$batch->id}")
        ->assertOk()
        ->assertSee('imports__stat', false)
        ->assertSeeInOrder(['New', '4', 'Matched', '2', 'Conflict', '1', 'Duplicate', '0', 'Skipped', '3']);
});
