<?php

use App\Imports\ImportMappingForm;
use App\Imports\ProposeImportBatch;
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
    $this->form = new ImportMappingForm();
    $this->headers = ['Artist', 'Title', 'release_id'];
});

it('reports an external id column without a source by its position', function () {
    $errors = $this->form->errors(['columns' => [0 => 'Artist.name', 2 => 'Work.external_ids'], 'sources' => [2 => ' ']], $this->headers);

    expect($errors)->toBe(['sources.2' => 'Choose a source for release_id.']);
});

it('accepts an external id column with a source', function () {
    $errors = $this->form->errors(['columns' => [2 => 'Work.external_ids'], 'sources' => [2 => 'discogs']], $this->headers);

    expect($errors)->toBe([]);
});

it('ignores empty edge and fixed node rows', function () {
    $input = [
        'edges' => [['type' => '', 'from' => '', 'to' => '']],
        'constants' => [['type' => '', 'label' => '', 'direction' => 'out', 'fixed_label' => '', 'fixed_name' => '', 'fixed_id' => '']],
    ];

    expect($this->form->errors($input, $this->headers))->toBe([])
        ->and($this->form->toMapping($input, $this->headers)['edges'])->toBe([])
        ->and($this->form->toMapping($input, $this->headers)['constants'])->toBe([]);
});

it('names a half filled edge row', function () {
    $errors = $this->form->errors(['edges' => [['type' => '', 'from' => '', 'to' => ''], ['type' => 'MADE', 'from' => 'Artist', 'to' => '']]], $this->headers);

    expect($errors)->toBe(['edges.1' => 'Edge row 2 needs a from kind, a relation and a to kind.']);
});

it('names a half filled fixed node row', function () {
    $errors = $this->form->errors(['constants' => [['type' => 'PART_OF', 'label' => 'Work', 'direction' => 'out', 'fixed_label' => 'Collection', 'fixed_name' => '']]], $this->headers);

    expect($errors)->toBe(['constants.0' => 'Fixed node row 1 needs a mapped kind, a relation, a fixed kind and a fixed node.']);
});

it('turns a picked fixed node into an id snapshot and a typed one into a name', function () {
    $mapping = $this->form->toMapping(['constants' => [
        ['type' => 'PART_OF', 'label' => 'Work', 'direction' => 'out', 'fixed_label' => 'Collection', 'fixed_name' => 'Vinyl', 'fixed_id' => 'abc'],
        ['type' => 'PART_OF', 'label' => 'Work', 'direction' => 'out', 'fixed_label' => 'Collection', 'fixed_name' => 'Tapes', 'fixed_id' => ''],
    ]], $this->headers);

    expect($mapping['constants'][0]['to'])->toBe(['label' => 'Collection', 'id' => 'abc', 'name' => 'Vinyl'])
        ->and($mapping['constants'][1]['to'])->toBe(['label' => 'Collection', 'name' => 'Tapes']);
});

it('shows a stored fixed node id in the form row', function () {
    $form = $this->form->toForm(['constants' => [['type' => 'PART_OF', 'from' => 'Work', 'to' => ['label' => 'Collection', 'id' => 'abc', 'name' => 'Vinyl']]]]);

    expect($form['constants'][0])->toMatchArray(['fixed_id' => 'abc', 'fixed_name' => 'Vinyl']);
});

it('redisplays submitted rows under their own index, also half filled ones without a relation', function () {
    $form = $this->form->fromInput([
        'columns' => [0 => 'Artist.name'],
        'edges' => [0 => ['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work'], 2 => ['type' => '', 'from' => 'Artist', 'to' => 'Work']],
        'constants' => [3 => ['type' => '', 'label' => 'Work', 'direction' => 'in', 'fixed_label' => 'Collection', 'fixed_name' => 'Vinyl', 'fixed_id' => 'abc']],
    ], $this->headers);

    expect($form['columns'])->toBe(['Artist' => 'Artist.name'])
        ->and($form['edges'])->toBe([0 => ['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work'], 2 => ['type' => '', 'from' => 'Artist', 'to' => 'Work']])
        ->and($form['constants'])->toBe([3 => ['type' => '', 'label' => 'Work', 'direction' => 'in', 'fixed_label' => 'Collection', 'fixed_name' => 'Vinyl', 'fixed_id' => 'abc']]);
});

it('answers a missing source and a half filled row with errors on the fields', function () {
    Storage::fake('local');
    Queue::fake();
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);
    $path = tempnam(sys_get_temp_dir(), 'form');
    file_put_contents($path, "Artist,Title\nNova,Night\n");
    $this->actingAs($user)->post('/imports', ['file' => new UploadedFile($path, 'export.csv', null, null, true), 'visibility' => 'shared']);
    $batch = ImportBatch::latest('id')->firstOrFail();

    $this->actingAs($user)->from("/imports/{$batch->id}")->post("/imports/{$batch->id}/proposals", [
        'columns' => [0 => 'Artist.name', 1 => 'Work.external_ids'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => '']],
    ])->assertSessionHasErrors(['sources.1', 'edges.0']);

    Queue::assertNotPushed(ProposeImportBatch::class);
});
