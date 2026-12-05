<?php

use Illuminate\Support\Facades\Blade;

test('the page renders the title, lede, actions, main column and aside', function () {
    $html = Blade::render(<<<'BLADE'
        <x-page title="People" lede="Everyone in the realm">
            <x-slot:actions><a href="/new">New</a></x-slot:actions>
            Main content
            <x-slot:aside>Side content</x-slot:aside>
        </x-page>
        BLADE);

    expect($html)
        ->toContain('<h1')->toContain('People')
        ->toContain('Everyone in the realm')
        ->toContain('<a href="/new">New</a>')
        ->toContain('Main content')
        ->toContain('page__aside')->toContain('Side content')
        ->not->toContain('page--narrow');
});

test('the aside, lede and actions markup is absent without their slots', function () {
    $html = Blade::render('<x-page title="People">Main content</x-page>');

    expect($html)
        ->toContain('Main content')
        ->not->toContain('page__aside')
        ->not->toContain('page__lede')
        ->not->toContain('page__actions');
});

test('the narrow attribute adds the narrow modifier', function () {
    $html = Blade::render('<x-page title="Sign in" narrow>Form</x-page>');

    expect($html)->toContain('page--narrow');
});
