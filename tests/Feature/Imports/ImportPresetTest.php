<?php

use App\Imports\ImportBatches;
use App\Imports\ImportMapping;
use App\Imports\ImportPresets;
use App\Imports\InvalidImportMapping;
use App\Models\ImportPreset;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->realm = Realm::factory()->create();
    $this->user = User::factory()->create();
    app(MembershipManager::class)->add($this->user, $this->realm, RealmRole::Contributor);
    $this->mapping = ImportMapping::fromArray([
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
    ]);
});

/**
 * Upload CSV contents as a batch of the realm.
 */
function uploadCsv(string $contents, Realm $realm, User $user): App\Models\ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'preset');
    file_put_contents($path, $contents);

    return app(ImportBatches::class)->upload($user, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);
}

it('saves a preset with its mapping per realm', function () {
    $preset = app(ImportPresets::class)->save($this->user, $this->realm, 'Discogs collection', $this->mapping);

    expect($preset->realm_id)->toBe($this->realm->id)
        ->and($preset->creator_id)->toBe($this->user->id)
        ->and($preset->mapping)->toBe($this->mapping->toArray());
});

it('replaces the preset of the same name in the realm', function () {
    $presets = app(ImportPresets::class);
    $presets->save($this->user, $this->realm, 'Discogs', $this->mapping);
    $presets->save($this->user, $this->realm, 'Discogs', $this->mapping);

    expect(ImportPreset::count())->toBe(1);
});

it('refuses users who may not write in the realm', function () {
    $reader = User::factory()->create();
    app(MembershipManager::class)->add($reader, $this->realm, RealmRole::ReaderOwn);

    app(ImportPresets::class)->save($reader, $this->realm, 'Nope', $this->mapping);
})->throws(AuthorizationException::class);

it('reapplies a preset to a second upload with the same columns', function () {
    $preset = app(ImportPresets::class)->save($this->user, $this->realm, 'Discogs', $this->mapping);
    $second = uploadCsv("Artist,Title,Extra\nNova,One,x\n", $this->realm, $this->user);

    $applied = app(ImportPresets::class)->apply($preset, $second);

    expect($applied->toArray())->toBe($this->mapping->toArray())
        ->and($second->fresh()->import_preset_id)->toBe($preset->id);
});

it('refuses a preset whose columns are missing from the file naming them', function () {
    $preset = app(ImportPresets::class)->save($this->user, $this->realm, 'Discogs', $this->mapping);
    $batch = uploadCsv("Band,Year\nNova,1999\n", $this->realm, $this->user);

    expect(fn () => app(ImportPresets::class)->apply($preset, $batch))
        ->toThrow(InvalidImportMapping::class, 'Artist, Title')
        ->and($batch->fresh()->import_preset_id)->toBeNull();
});

it('refuses a preset of another realm', function () {
    $other = Realm::factory()->create();
    $preset = app(ImportPresets::class)->save(User::factory()->create(['is_global_admin' => true]), $other, 'Foreign', $this->mapping);
    $batch = uploadCsv("Artist,Title\nNova,One\n", $this->realm, $this->user);

    app(ImportPresets::class)->apply($preset, $batch);
})->throws(InvalidImportMapping::class);
