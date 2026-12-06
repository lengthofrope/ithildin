<?php

use App\Imports\Suggestion\MappingSuggestionStatus;
use App\Models\ImportBatch;
use App\Models\ImportPreset;
use App\Models\ImportRow;
use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    Storage::fake('local');
});

/**
 * A member with the role in a fresh realm, made active.
 */
function suggestionScreenMember(RealmRole $role = RealmRole::Contributor): User
{
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    return $user->refresh();
}

/**
 * A batch with a stored CSV of the headers Artist and Title and the given suggestion state.
 *
 * @param array<string, mixed> $attributes
 */
function suggestionScreenBatch(User $user, ?MappingSuggestionStatus $status, ?array $suggestion = null, array $attributes = []): ImportBatch
{
    Storage::disk('local')->put('imports/screen.csv', "Artist,Title\nNova,Night\n");
    $batch = ImportBatch::factory()->create([
        'realm_id' => $user->active_realm_id,
        'uploader_id' => $user->id,
        'visibility' => 'shared',
        'stored_path' => 'imports/screen.csv',
        'original_name' => 'screen.csv',
        'mapping_suggestion' => $suggestion,
        'mapping_suggestion_status' => $status,
        ...$attributes,
    ]);
    ImportRow::factory()->create(['import_batch_id' => $batch->id, 'realm_id' => $batch->realm_id, 'row_number' => 1, 'data' => ['Artist' => 'Nova', 'Title' => 'Night']]);

    return $batch;
}

/**
 * A stored suggestion with two columns, a fixed node by name and a dropped part.
 *
 * @return array<string, mixed>
 */
function suggestionScreenData(): array
{
    return [
        'description' => 'Vinyl collection export',
        'mapping' => [
            'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title'],
            'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
            'constants' => [['type' => 'PART_OF', 'from' => 'Work', 'to' => ['label' => 'Collection', 'name' => 'Vinyl']]],
            'check_labels' => [],
        ],
        'reasons' => ['Artist' => 'Names the performer', 'Title' => 'The release title'],
        'new_fixed' => [0],
        'dropped' => [['part' => 'Column Year', 'reason' => 'Unknown property']],
        'owner' => null,
        'preset_id' => null,
    ];
}

it('fills the form with a done suggestion, its description, reasons, new marker and dropped parts', function () {
    $user = suggestionScreenMember();
    $batch = suggestionScreenBatch($user, MappingSuggestionStatus::Done, suggestionScreenData());

    $this->actingAs($user)->get(route('imports.show', $batch))
        ->assertOk()
        ->assertSee('Ithildin thinks this is: Vinyl collection export')
        ->assertSee('Names the performer')
        ->assertSee('The release title')
        ->assertSee('Column Year')
        ->assertSee('Unknown property')
        ->assertSee('value="Vinyl"', false)
        ->assertSee('data-new-fixed', false)
        ->assertSee('value="Vinyl collection export"', false)
        ->assertSeeInOrder(['<option value="Artist.name" selected', 'Artist.name'], false);
});

it('lets a proposed mapping win over the suggestion', function () {
    $user = suggestionScreenMember();
    $batch = suggestionScreenBatch($user, MappingSuggestionStatus::Done, suggestionScreenData(), [
        'mapping' => ['columns' => ['Artist' => 'Artist.name'], 'edges' => [], 'constants' => [], 'check_labels' => []],
    ]);

    $this->actingAs($user)->get(route('imports.show', $batch))
        ->assertOk()
        ->assertDontSee('value="Vinyl"', false)
        ->assertDontSee('<option value="Work.title" selected', false);
});

it('shows that a suggestion is being made and polls while queued or running', function (MappingSuggestionStatus $status) {
    $user = suggestionScreenMember();
    $batch = suggestionScreenBatch($user, $status);

    $this->actingAs($user)->get(route('imports.show', $batch))
        ->assertOk()
        ->assertSee('Ithildin is suggesting a mapping')
        ->assertSee('data-suggestion-status="'.$status->value.'"', false);
})->with([MappingSuggestionStatus::Queued, MappingSuggestionStatus::Running]);

it('offers Suggest again for a batch left at queued but not while the suggestion runs', function () {
    $user = suggestionScreenMember();

    $this->actingAs($user)->get(route('imports.show', suggestionScreenBatch($user, MappingSuggestionStatus::Queued)))->assertSee('Suggest again');
    $this->actingAs($user)->get(route('imports.show', suggestionScreenBatch($user, MappingSuggestionStatus::Running)))->assertDontSee('Suggest again');
});

it('prefills the preset name with the description, not the name of a preset recognised before', function () {
    $user = suggestionScreenMember();
    $preset = ImportPreset::query()->create(['realm_id' => $user->active_realm_id, 'creator_id' => $user->id, 'name' => 'Discogs export', 'mapping' => suggestionScreenData()['mapping']]);
    $batch = suggestionScreenBatch($user, MappingSuggestionStatus::Done, suggestionScreenData(), ['import_preset_id' => $preset->id]);

    $this->actingAs($user)->get(route('imports.show', $batch))
        ->assertOk()
        ->assertSee('value="Vinyl collection export"', false)
        ->assertDontSee('value="Discogs export"', false);
});

it('leaves the suggested owner out when the batch was proposed with a mapping', function () {
    $user = suggestionScreenMember();
    $suggestion = [...suggestionScreenData(), 'owner' => ['node_id' => 'p-1', 'relation' => 'OWNS', 'label' => 'Work']];
    $batch = suggestionScreenBatch($user, MappingSuggestionStatus::Done, $suggestion, [
        'mapping' => ['columns' => ['Artist' => 'Artist.name'], 'edges' => [], 'constants' => [], 'check_labels' => []],
    ]);

    $this->actingAs($user)->get(route('imports.show', $batch))
        ->assertOk()
        ->assertDontSee('<option value="OWNS" selected', false);
});

it('shows the failure reason above an empty form', function () {
    $user = suggestionScreenMember();
    $batch = suggestionScreenBatch($user, MappingSuggestionStatus::Failed, null, ['mapping_suggestion_reason' => 'No suggestion could be made: timeout']);

    $this->actingAs($user)->get(route('imports.show', $batch))
        ->assertOk()
        ->assertSee('No suggestion could be made: timeout')
        ->assertSee('Suggest again');
});

it('says a preset was recognised', function () {
    $user = suggestionScreenMember();
    $batch = suggestionScreenBatch($user, MappingSuggestionStatus::Recognised, ['preset_id' => 1, 'preset_name' => 'Discogs export']);

    $this->actingAs($user)->get(route('imports.show', $batch))
        ->assertOk()
        ->assertSee('Recognised as preset Discogs export');
});

it('tells whether the data of the suggestion leaves the machine', function () {
    $user = suggestionScreenMember();
    $batch = suggestionScreenBatch($user, MappingSuggestionStatus::Done, suggestionScreenData());

    $this->actingAs($user)->get(route('imports.show', $batch))
        ->assertOk()
        ->assertSee('Leaves this machine:');
});

it('shows Suggest again to members who may write and hides the suggestion from readers', function () {
    $user = suggestionScreenMember();
    $batch = suggestionScreenBatch($user, MappingSuggestionStatus::Done, suggestionScreenData());
    $this->actingAs($user)->get(route('imports.show', $batch))->assertSee('Suggest again')->assertSee(route('imports.suggestion.store', $batch), false);

    $reader = User::factory()->create();
    app(MembershipManager::class)->add($reader, Realm::find($batch->realm_id), RealmRole::ReaderAll);
    app(ActiveRealmSwitcher::class)->switch($reader, Realm::find($batch->realm_id));
    $this->actingAs($reader->refresh())->get(route('imports.show', $batch))->assertOk()->assertDontSee('Ithildin thinks')->assertDontSee('Suggest again');
});

it('fills the owner from the suggestion when nothing was saved', function () {
    $user = suggestionScreenMember();
    $suggestion = [...suggestionScreenData(), 'owner' => ['node_id' => 'p-1', 'relation' => 'OWNS', 'label' => 'Work']];
    $batch = suggestionScreenBatch($user, MappingSuggestionStatus::Done, $suggestion);

    $this->actingAs($user)->get(route('imports.show', $batch))
        ->assertOk()
        ->assertSee('name="owner_node_id" type="hidden" value="p-1"', false)
        ->assertSee('<option value="OWNS" selected', false);
});
