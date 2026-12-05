<?php

use Illuminate\Support\Facades\Blade;

test('the empty state renders its sentence and optional title and action', function () {
    $html = Blade::render(<<<'BLADE'
        <x-empty title="Nothing to review">
            Notes appear here after extraction.
            <x-slot:action><a href="/">Write a note</a></x-slot:action>
        </x-empty>
        BLADE);

    expect($html)
        ->toContain('class="empty"')
        ->toContain('Nothing to review')
        ->toContain('Notes appear here after extraction.')
        ->toContain('<a href="/">Write a note</a>');
});

test('the empty state has no title or action markup without them', function () {
    $html = Blade::render('<x-empty>Nothing yet.</x-empty>');

    expect($html)->toContain('Nothing yet.')->not->toContain('empty__title')->not->toContain('empty__action');
});
