<?php

use App\Extraction\ExtractionPrompt;
use App\Models\Note;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->note = Note::factory()->create([
        'author_id' => User::factory()->create(['name' => 'Bas'])->id,
        'text' => 'I am a big fan of Björk since 2019.',
        'created_at' => '2026-03-12 10:00:00',
    ]);
    $this->candidates = [['id' => 'artist-bjork', 'label' => 'Artist', 'name' => 'Björk']];
});

/**
 * All message contents joined, for asserting what the model is told.
 *
 * @param list<array{role: string, content: string}> $messages
 */
function promptText(array $messages): string
{
    return implode("\n", array_column($messages, 'content'));
}

it('starts with a system message and ends with the note as the user message', function () {
    $messages = app(ExtractionPrompt::class)->messages($this->note, $this->candidates);

    expect(array_column($messages, 'role'))->toBe(['system', 'user'])
        ->and($messages[1]['content'])->toContain('I am a big fan of Björk since 2019.');
});

it('lists the labels with their naming property and properties, and the relationship types with their endpoints', function () {
    $text = promptText(app(ExtractionPrompt::class)->messages($this->note, $this->candidates));

    expect($text)->toContain('Person (named by name; properties: name, aliases, birth_year)')
        ->toContain('Work (named by title; properties: title, aliases, kind, year, external_ids)')
        ->toContain('OWNS: Person -> Work | Collection')
        ->toContain('LIKES: Person -> Work | Artist');
});

it('leaves out the note label and the relationship types extraction may not propose', function () {
    $text = promptText(app(ExtractionPrompt::class)->messages($this->note, $this->candidates));

    expect($text)->not->toContain('Note (named by')
        ->not->toContain('SAME_AS:')
        ->not->toContain('MENTIONED_IN:');
});

it('names the author and the date the note was written', function () {
    $text = app(ExtractionPrompt::class)->messages($this->note, $this->candidates)[1]['content'];

    expect($text)->toContain('Author: Bas')->toContain('Written on: 2026-03-12');
});

it('lists the candidates with their ids', function () {
    $text = app(ExtractionPrompt::class)->messages($this->note, $this->candidates)[1]['content'];

    expect($text)->toContain('[artist-bjork] Artist: Björk');
});

it('says there are no candidates when the lookup found none', function () {
    $text = app(ExtractionPrompt::class)->messages($this->note, [])[1]['content'];

    expect($text)->toContain('Existing entities: none');
});
