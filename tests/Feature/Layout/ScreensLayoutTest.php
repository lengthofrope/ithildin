<?php

use App\Extraction\ExtractionStatus;
use App\Models\Note;
use App\Models\Realm;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReviewScreens;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->realm = Realm::factory()->create(['name' => 'Music']);
    $this->user = ReviewScreens::member($this->realm, RealmRole::RealmAdmin);
});

test('the notes screen uses the page layout with a status badge and a truncated text cell', function () {
    Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->user->id, 'text' => 'A long note']);

    $html = $this->actingAs($this->user)->get('/notes')->assertOk()->getContent();

    expect($html)->toContain('class="page"')->toContain('page__title')
        ->toContain('badge badge--')->toContain('data-embedding-status=')
        ->toContain('notes__text')->not->toContain('shell__title');
});

test('the notes table cells carry labels so a phone can stack them as cards', function () {
    Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->user->id, 'text' => 'Card note']);

    $html = $this->actingAs($this->user)->get('/notes')->assertOk()->getContent();

    expect($html)->toContain('data-label="Status"');
});

test('an empty notes screen explains itself with the empty state', function () {
    $html = $this->actingAs($this->user)->get('/notes')->assertOk()->getContent();

    expect($html)->toContain('class="empty"')->toContain('No notes in Music yet.');
});

test('a single note uses the page layout', function () {
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->user->id, 'text' => 'Only note']);

    $html = $this->actingAs($this->user)->get(route('notes.show', $note->id))->assertOk()->getContent();

    expect($html)->toContain('page__title')->not->toContain('shell__title');
});

test('the data screen uses the page layout and shares the notes table', function () {
    Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->user->id, 'text' => 'Mine']);

    $html = $this->actingAs($this->user)->get('/account/data')->assertOk()->getContent();

    expect($html)->toContain('page__title')->toContain('badge badge--')->not->toContain('shell__title');
});

test('the review screen shows the metrics as stat tiles', function () {
    $html = $this->actingAs($this->user)->get('/review')->assertOk()->getContent();

    expect($html)->toContain('page__title')->toContain('data-stat="share"')
        ->toContain('data-stat="duplicates"')->toContain('data-stat="reviewed"');
});

test('an empty review queue explains that notes appear after extraction', function () {
    $html = $this->actingAs($this->user)->get('/review')->assertOk()->getContent();

    expect($html)->toContain('class="empty"')->toContain('after extraction');
});

test('the empty review page shows a number in every stat tile', function () {
    $html = $this->actingAs($this->user)->get('/review')->assertOk()->getContent();

    expect($html)->toMatch('/data-stat="share"><span class="stat__value">0<\/span> <span class="stat__label">reviewed items<\/span>/')
        ->toMatch('/data-stat="duplicates"><span class="stat__value">0</')
        ->toMatch('/data-stat="reviewed"><span class="stat__value">0</')
        ->not->toContain('–')->not->toContain('No reviewed items yet');
});

test('the extraction review page puts the source note in the aside', function () {
    $extraction = ReviewScreens::likes(ReviewScreens::extraction($this->user, $this->realm, ExtractionStatus::Proposed, 'Bas likes Björk'));

    $html = $this->actingAs($this->user)->get(route('review.show', $extraction))->assertOk()->getContent();

    [$main, $aside] = explode('<aside class="page__aside">', $html);

    expect($aside)->toContain('Bas likes Björk')->and($main)->not->toContain('review__note-card');
});

test('the ask screen puts the form in the page and suggested questions below it', function () {
    $html = $this->actingAs($this->user)->get('/ask')->assertOk()->getContent();

    expect($html)->toContain('page__title')->toContain('name="question"')->toContain('ask__suggestions')
        ->not->toContain('shell__title');
});

test('the security screen is a narrow page with each section as a card', function () {
    $html = $this->actingAs($this->user)->get('/account/security')->assertOk()->getContent();

    expect($html)->toContain('page page--narrow')->toContain('account-card')->not->toContain('class="account"');
});
