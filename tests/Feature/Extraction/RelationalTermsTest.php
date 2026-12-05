<?php

use App\Extraction\RelationalTerms;

it('gives no term for a relation of someone else or without "my" unless the term may stand bare', function (string $text) {
    expect(app(RelationalTerms::class)->in($text))->toBe([]);
})->with([
    'her sister' => 'I met her sister today',
    'Lisa\'s dad' => 'Lisa\'s dad called',
    'Lisa’s dad' => 'Lisa’s dad called',
    'a child' => 'a child laughed',
    'the son' => 'the son of the baker',
    'his mum' => 'his mum cooked',
    'sister' => 'sister act was on tv',
]);

it('gives a term after "my" and for a bare dad or mum', function (string $text, string $phrase) {
    expect(array_column(app(RelationalTerms::class)->in($text), 'phrase'))->toBe([$phrase]);
})->with([
    'my sister' => ['I met my sister today', 'my sister'],
    'dad' => ['dad called', 'dad'],
    'My Dad' => ['My Dad called', 'my dad'],
]);

it('counts a later occurrence of a term when an earlier one belongs to someone else', function () {
    expect(app(RelationalTerms::class)->in('her sister and my sister'))
        ->toBe([['phrase' => 'my sister', 'type' => 'SIBLING_OF', 'direction' => 'both']]);
});
