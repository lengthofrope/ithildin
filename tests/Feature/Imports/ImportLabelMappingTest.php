<?php

use App\Imports\ImportBatches;
use App\Imports\ImportMapping;
use App\Imports\ImportReview;
use App\Imports\ProposeImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * A mapping that links a record label to the release it put out.
 *
 * @return array<string, mixed>
 */
function labelMapping(): array
{
    return [
        'columns' => ['Label' => 'Organization.name', 'label_id' => 'Organization.external_ids.discogs', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'RELEASED', 'from' => 'Organization', 'to' => 'Work']],
        'constants' => [],
        'check_labels' => [],
    ];
}

it('accepts a mapping with a label id and a RELEASED edge', function () {
    $mapping = ImportMapping::fromArray(labelMapping());

    expect($mapping->targets()['label_id'])->toBe(['label' => 'Organization', 'property' => 'external_ids', 'source' => 'discogs'])
        ->and($mapping->edges())->toHaveCount(1);
});

it('writes the label with its discogs id and the RELEASED edge', function () {
    Storage::fake('local');
    $admin = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);
    $path = tempnam(sys_get_temp_dir(), 'label');
    file_put_contents($path, "Label,label_id,Title,release_id\nWarp,23528,Night Signals,100007\n");
    $batch = app(ImportBatches::class)->upload($admin, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);
    ProposeImportBatch::dispatch($batch->id, labelMapping());

    app(ImportReview::class)->approve($admin, $batch->fresh());

    $rows = [];
    foreach ($this->graph()->run('MATCH (o:Organization)-[r:RELEASED]->(w:Work) RETURN o.name AS name, o.external_ids AS ids, w.title AS title') as $row) {
        $rows[] = $row->toArray();
    }

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['name'])->toBe('Warp')
        ->and($rows[0]['title'])->toBe('Night Signals')
        ->and(collect($rows[0]['ids'])->all())->toBe(['discogs:23528']);
});
