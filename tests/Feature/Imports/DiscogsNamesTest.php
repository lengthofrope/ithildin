<?php

use App\Imports\DiscogsNames;
use App\Imports\ImportBatches;
use App\Imports\ImportMapping;
use App\Imports\ImportProposer;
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
 * The mapping with the external id source of the artist column.
 */
function namesMapping(string $source): ImportMapping
{
    return ImportMapping::fromArray([
        'columns' => ['Artist' => 'Artist.name', 'artist_id' => "Artist.external_ids.{$source}", 'Title' => 'Work.title'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
    ]);
}

it('strips the trailing number of a Discogs name for a label with a Discogs id column', function (string $name, string $expected) {
    expect((new DiscogsNames())->clean($name, 'Artist', namesMapping('discogs')))->toBe($expected);
})->with([
    'disambiguation' => ['Oasis (2)', 'Oasis'],
    'several digits' => ['Nova (12)', 'Nova'],
    'padded' => ['  Oasis (2) ', 'Oasis'],
    'no number' => ['Oasis', 'Oasis'],
    'words in brackets' => ['Oasis (live)', 'Oasis (live)'],
    'only a number' => ['(2)', '(2)'],
    'inside the name' => ['Oasis (2) Band', 'Oasis (2) Band'],
]);

it('keeps names for other sources and for labels without a Discogs id column', function () {
    $names = new DiscogsNames();

    expect($names->clean('Oasis (2)', 'Artist', namesMapping('musicbrainz')))->toBe('Oasis (2)')
        ->and($names->clean('Night (2)', 'Work', namesMapping('discogs')))->toBe('Night (2)');
});

it('keeps the title of a work with a Discogs id, since Discogs numbers only artist and label names', function () {
    $mapping = ImportMapping::fromArray([
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
    ]);

    expect((new DiscogsNames())->clean('Peter Gabriel (3)', 'Work', $mapping))->toBe('Peter Gabriel (3)');
});

it('matches an imported name with a Discogs number to the existing node', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);
    $this->graph()->run("CREATE (:Artist {id: 'oasis-1', realm_id: \$realmId, name: 'Oasis'})", ['realmId' => $realm->id]);
    $this->mentionBareNodes();
    $path = tempnam(sys_get_temp_dir(), 'names');
    file_put_contents($path, "Artist,artist_id,Title\nOasis (2),55,Definitely\n");
    $batch = app(ImportBatches::class)->upload($user, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);

    app(ImportProposer::class)->propose($batch, namesMapping('discogs'));

    $artist = collect($batch->rows()->first()->proposal['nodes'])->firstWhere('label', 'Artist');

    expect($artist)->toMatchArray(['id' => 'oasis-1', 'match' => 'matched'])
        ->and($artist['properties']['name'])->toBe('Oasis');
});

it('strips the trailing number of a name from the Discogs API without needing a mapping', function (string $name, string $expected) {
    expect((new DiscogsNames())->stripNumber($name))->toBe($expected);
})->with([
    'disambiguation' => ['Oasis (2)', 'Oasis'],
    'padded' => ['  Nova (12) ', 'Nova'],
    'no number' => ['Oasis', 'Oasis'],
    'words in brackets' => ['Oasis (live)', 'Oasis (live)'],
]);
