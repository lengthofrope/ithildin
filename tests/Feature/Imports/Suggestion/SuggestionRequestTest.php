<?php

use App\Imports\ImportBatches;
use App\Imports\Suggestion\MappingSuggestionPrompt;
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

it('holds the ontology, the external id sources, the headers, the sample rows and the candidates, and no other rows', function () {
    $sample = SuggestionSample::of(uploadSuggestionCsv(numberedSuggestionCsv(30), $this->realm, $this->user));
    $candidates = [
        'person' => ['id' => 'person-bas', 'label' => 'Person', 'name' => 'Bas'],
        'collections' => [['id' => 'collection-vinyl', 'label' => 'Collection', 'name' => 'Vinyl Collection']],
        'matches' => [['value' => 'Artist 3', 'column' => 'Artist', 'id' => 'artist-3', 'label' => 'Artist', 'name' => 'Artist 3']],
    ];

    $messages = app(MappingSuggestionPrompt::class)->messages($sample, $candidates);
    [$system, $user] = [$messages[0]['content'], $messages[1]['content']];
    $everything = $system."\n".$user;

    expect(array_column($messages, 'role'))->toBe(['system', 'user'])
        ->and($system)->toContain('Work (named by title; properties: title, aliases, kind, year, external_ids)')
        ->and($system)->toContain('Collection (named by name; properties: name, aliases, owner)')
        ->and($system)->toContain('MADE: Artist | Person -> Work')
        ->and($system)->toContain('PART_OF: Work -> Collection')
        ->and($system)->toContain('discogs, tmdb, musicbrainz')
        ->and($everything)->not->toContain('Note')
        ->and($everything)->not->toContain('MENTIONED_IN')
        ->and($everything)->not->toContain('SAME_AS')
        ->and($user)->toContain('"headers":["Artist","Title"]')
        ->and($user)->toContain('Row 1 text')
        ->and($user)->toContain('Row 10 text')
        ->and($user)->not->toContain('Row 11 text')
        ->and($user)->toContain('person-bas')
        ->and($user)->toContain('collection-vinyl')
        ->and($user)->toContain('artist-3');
});
