<?php

use App\Notes\Chunker;

it('returns one chunk covering a short text', function () {
    $chunks = (new Chunker(1500, 200))->chunk('A short note.');

    expect($chunks)->toHaveCount(1)
        ->and($chunks[0])->toMatchArray(['position' => 0, 'start' => 0, 'length' => 13]);
});

it('returns one chunk with zero length for no text without failing', function () {
    expect((new Chunker(100, 20))->chunk(''))->toHaveCount(1);
});

it('splits a long text into overlapping chunks on word boundaries that cover the whole text', function () {
    $text = implode(' ', array_map(fn (int $i) => "word{$i}", range(1, 200)));
    $chunks = (new Chunker(100, 30))->chunk($text);

    expect(count($chunks))->toBeGreaterThan(5);

    $covered = 0;
    foreach ($chunks as $index => $chunk) {
        $slice = substr($text, $chunk['start'], $chunk['length']);

        expect($chunk['position'])->toBe($index)
            ->and($chunk['length'])->toBeLessThanOrEqual(100)
            ->and($slice)->toBe(trim($slice))
            ->and($chunk['start'] === 0 || $text[$chunk['start'] - 1] === ' ')->toBeTrue()
            ->and($chunk['start'] + $chunk['length'] === strlen($text) || $text[$chunk['start'] + $chunk['length']] === ' ')->toBeTrue();

        if ($index > 0) {
            expect($chunk['start'])->toBeLessThan($covered)
                ->and($covered - $chunk['start'])->toBeGreaterThan(0)
                ->and($covered - $chunk['start'])->toBeLessThanOrEqual(30);
        }

        $covered = $chunk['start'] + $chunk['length'];
    }

    expect($chunks[0]['start'])->toBe(0)->and($covered)->toBe(strlen($text));
});

it('splits multibyte text by characters', function () {
    $text = str_repeat('één zoë ', 40);
    $chunks = (new Chunker(50, 10))->chunk($text);

    foreach ($chunks as $chunk) {
        expect(mb_substr($text, $chunk['start'], $chunk['length']))->not->toBe('');
    }
    expect(end($chunks)['start'] + end($chunks)['length'])->toBe(mb_strlen(rtrim($text)));
});

it('splits a word longer than the chunk size hard instead of looping', function () {
    $chunks = (new Chunker(10, 2))->chunk(str_repeat('x', 35));

    expect(count($chunks))->toBeGreaterThan(3)
        ->and(end($chunks)['start'] + end($chunks)['length'])->toBe(35);
});
