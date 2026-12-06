<?php

use App\Imports\ImportBatchStatus;
use App\Models\ImportBatch;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../../Fixtures/word/docx-fixture.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->withoutVite();
    Queue::fake();
    $this->realm = Realm::factory()->create();
});

/**
 * A member of the test realm with the role, made active.
 */
function wordMember(RealmRole $role, Realm $realm): User
{
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    return $user->refresh();
}

/**
 * A .docx upload with two paragraphs.
 */
function wordUpload(string $name = 'plan.docx'): UploadedFile
{
    return new UploadedFile(docxFixture([['paragraph', 'Anna lives in Utrecht.'], ['paragraph', 'Bob lives in Delft.']]), $name, null, null, true);
}

it('shows the upload form to writers only', function () {
    $this->actingAs(wordMember(RealmRole::Contributor, $this->realm))->get('/imports/word')->assertOk()->assertSee('name="files[]"', false);
    $this->actingAs(wordMember(RealmRole::ReaderAll, $this->realm))->get('/imports/word')->assertOk()->assertDontSee('name="files[]"', false);
});

it('imports several documents at once and shows the batch with its notes', function () {
    $user = wordMember(RealmRole::Contributor, $this->realm);

    $response = $this->actingAs($user)->post('/imports/word', ['files' => [wordUpload('a.docx'), wordUpload('b.docx')], 'visibility' => 'shared']);

    $batch = ImportBatch::query()->where('kind', 'word')->sole();
    $response->assertRedirect(route('imports.word.show', $batch));
    $page = $this->actingAs($user)->get(route('imports.word.show', $batch))->assertOk()->assertSee('a.docx')->assertSee('Duplicate');
    foreach (Note::query()->where('import_batch_id', $batch->id)->get() as $note) {
        $page->assertSee('/notes/'.$note->id, false);
    }
});

it('reports an invalid file by name and still imports the others', function () {
    $user = wordMember(RealmRole::Contributor, $this->realm);
    $bad = tempnam(sys_get_temp_dir(), 'bad');
    file_put_contents($bad, 'nope');

    $this->actingAs($user)->post('/imports/word', ['files' => [new UploadedFile($bad, 'broken.docx', null, null, true), wordUpload()], 'visibility' => 'shared'])
        ->assertRedirect();

    $this->actingAs($user)->get('/imports/word')->assertSee('broken.docx');
    expect(Note::count())->toBe(2);
});

it('answers with the rejected files when nothing could be imported', function () {
    $user = wordMember(RealmRole::Contributor, $this->realm);
    $bad = tempnam(sys_get_temp_dir(), 'bad');
    file_put_contents($bad, 'nope');

    $this->actingAs($user)->post('/imports/word', ['files' => [new UploadedFile($bad, 'broken.docx', null, null, true)], 'visibility' => 'shared'])
        ->assertRedirect('/imports/word')
        ->assertSessionHas('word_rejected');
    expect(ImportBatch::count())->toBe(0);
});

it('shows the message of every rejected upload that shares a name', function () {
    $user = wordMember(RealmRole::Contributor, $this->realm);
    $txt = tempnam(sys_get_temp_dir(), 'txt');
    $bad = tempnam(sys_get_temp_dir(), 'bad');
    file_put_contents($txt, 'plain');
    file_put_contents($bad, 'nope');

    $this->actingAs($user)->post('/imports/word', ['files' => [
        new UploadedFile($txt, 'same.docx', null, null, true),
        new UploadedFile($bad, 'same.docx', null, null, true),
    ], 'visibility' => 'shared'])->assertRedirect('/imports/word');

    $response = $this->actingAs($user)->get('/imports/word');
    expect(substr_count($response->getContent(), 'same.docx'))->toBe(2);
});

it('requires files and refuses readers', function () {
    $this->actingAs(wordMember(RealmRole::Contributor, $this->realm))->post('/imports/word', ['visibility' => 'shared'])->assertSessionHasErrors('files');
    $this->actingAs(wordMember(RealmRole::ReaderAll, $this->realm))->post('/imports/word', ['files' => [wordUpload()], 'visibility' => 'shared'])->assertForbidden();
});

it('lets only realm admins undo a batch and then hides its notes', function () {
    $contributor = wordMember(RealmRole::Contributor, $this->realm);
    $this->actingAs($contributor)->post('/imports/word', ['files' => [wordUpload()], 'visibility' => 'shared']);
    $batch = ImportBatch::query()->where('kind', 'word')->sole();

    $this->actingAs($contributor)->get(route('imports.word.undo.confirm', $batch))->assertForbidden();
    $this->actingAs($contributor)->delete(route('imports.word.undo.destroy', $batch))->assertForbidden();

    $admin = wordMember(RealmRole::RealmAdmin, $this->realm);
    $this->actingAs($admin)->get(route('imports.word.undo.confirm', $batch))->assertOk();
    $this->actingAs($admin)->delete(route('imports.word.undo.destroy', $batch))->assertRedirect(route('imports.word.show', $batch));

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Undone)
        ->and(Note::query()->whereNull('withdrawn_at')->count())->toBe(0);
    $this->actingAs($admin)->get('/notes')->assertDontSee('Anna lives in Utrecht');
});

it('does not show structured batches or other realms on the word pages', function () {
    $user = wordMember(RealmRole::Contributor, $this->realm);
    $structured = ImportBatch::factory()->create(['realm_id' => $this->realm->id]);
    $foreign = ImportBatch::factory()->create(['kind' => 'word']);

    $this->actingAs($user)->get(route('imports.word.show', $structured))->assertNotFound();
    $this->actingAs($user)->get(route('imports.word.show', $foreign))->assertNotFound();
});

it('says document import and accepts docx and pdf files', function () {
    $this->actingAs(wordMember(RealmRole::Contributor, $this->realm))->get('/imports/word')
        ->assertOk()
        ->assertSeeText('Document import')
        ->assertSeeText('Upload documents')
        ->assertSeeText('DOCX or PDF files')
        ->assertSee('accept=".docx,.pdf"', false);
});

it('labels the imports index button Document imports', function () {
    $this->actingAs(wordMember(RealmRole::Contributor, $this->realm))->get('/imports')
        ->assertOk()
        ->assertSeeText('Document imports');
});
