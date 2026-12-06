<?php

use App\Imports\Word\ChunkPacker;

it('joins paragraphs with a blank line while they fit', function () {
    expect((new ChunkPacker(100))->pack(['One.', 'Two.', 'Three.']))->toBe(["One.\n\nTwo.\n\nThree."]);
});

it('starts a new text on a paragraph boundary when the next paragraph does not fit', function () {
    $packer = new ChunkPacker(20);

    expect($packer->pack(['aaaaaaaaaa', 'bbbbbbbbbb', 'cccccccccc']))->toBe(['aaaaaaaaaa', 'bbbbbbbbbb', 'cccccccccc']);
});

it('breaks a long paragraph on sentence boundaries', function () {
    $packer = new ChunkPacker(25);

    expect($packer->pack(['First sentence here. Second sentence here. Third one.']))
        ->toBe(['First sentence here.', 'Second sentence here.', 'Third one.']);
});

it('keeps sentences of a long paragraph together while they fit, joined by a space', function () {
    $packer = new ChunkPacker(30);

    expect($packer->pack(['One two. Three four. Five six seven eight nine ten.']))
        ->toBe(['One two. Three four.', 'Five six seven eight nine ten.']);
});

it('slices a sentence longer than the maximum on character boundaries', function () {
    $packer = new ChunkPacker(5);

    expect($packer->pack(['abcdefghijkl']))->toBe(['abcde', 'fghij', 'kl']);
});

it('returns nothing for no paragraphs', function () {
    expect((new ChunkPacker(10))->pack([]))->toBe([]);
});

it('never returns a text over the maximum', function () {
    $texts = (new ChunkPacker(12))->pack(['Hello there world. Another sentence follows.', 'Short.']);

    foreach ($texts as $text) {
        expect(mb_strlen($text))->toBeLessThanOrEqual(12);
    }
});

it('keeps a long paragraph with invalid UTF-8 by slicing it instead of dropping it', function () {
    $paragraph = "abcdefgh\xFFijkl. Mnop.";

    expect(implode('', (new ChunkPacker(5))->pack([$paragraph])))->toBe($paragraph);
});
