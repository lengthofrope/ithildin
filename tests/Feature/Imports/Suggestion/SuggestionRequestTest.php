<?php

use App\Imports\ImportBatches;
use App\Imports\Suggestion\SuggestionSample;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->realm = Realm::factory()->create();
    $this->user = User::factory()->create();
    app(MembershipManager::class)->add($this->user, $this->realm, RealmRole::Contributor);
});

/**
 * Upload CSV contents as a batch of the realm, for the suggestion request tests.
 */
function uploadSuggestionCsv(string $contents, Realm $realm, User $user): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'suggest');
    file_put_contents($path, $contents);

    return app(ImportBatches::class)->upload($user, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);
}

/**
 * A CSV with an Artist and a Title column and the given number of numbered rows.
 */
function numberedSuggestionCsv(int $rows): string
{
    $lines = ['Artist,Title'];

    for ($number = 1; $number <= $rows; $number++) {
        $lines[] = "Artist {$number},Row {$number} text";
    }

    return implode("\n", $lines)."\n";
}

it('gives the headers and the first 10 stored rows', function () {
    $sample = SuggestionSample::of(uploadSuggestionCsv(numberedSuggestionCsv(30), $this->realm, $this->user));

    expect($sample->headers)->toBe(['Artist', 'Title'])
        ->and($sample->rows)->toHaveCount(10)
        ->and($sample->rows[0])->toBe(['Artist' => 'Artist 1', 'Title' => 'Row 1 text'])
        ->and($sample->rows[9])->toBe(['Artist' => 'Artist 10', 'Title' => 'Row 10 text']);
});

it('gives every row of a batch with fewer than 10', function () {
    $sample = SuggestionSample::of(uploadSuggestionCsv(numberedSuggestionCsv(3), $this->realm, $this->user));

    expect($sample->rows)->toHaveCount(3);
});

it('cuts every cell to 200 characters', function () {
    $long = str_repeat('é', 250);
    $sample = SuggestionSample::of(uploadSuggestionCsv("Artist,Title\nShort,{$long}\n", $this->realm, $this->user));

    expect($sample->rows[0]['Title'])->toBe(str_repeat('é', 200))
        ->and($sample->rows[0]['Artist'])->toBe('Short');
});
