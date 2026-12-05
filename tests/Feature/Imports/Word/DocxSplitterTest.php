<?php

use App\Imports\Word\DocxSplitter;
use App\Imports\Word\InvalidDocxFile;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

/**
 * Write a .docx with the given blocks to a temporary file; a block is ['heading', text] or ['paragraph', text].
 *
 * @param list<array{0: string, 1: string}> $blocks
 */
function docxFixture(array $blocks): string
{
    $word = new PhpWord();
    $word->addTitleStyle(1, ['bold' => true]);
    $section = $word->addSection();

    foreach ($blocks as [$kind, $text]) {
        $kind === 'heading' ? $section->addTitle($text, 1) : $section->addText($text);
    }

    $path = tempnam(sys_get_temp_dir(), 'docx').'.docx';
    IOFactory::createWriter($word, 'Word2007')->save($path);

    return $path;
}

it('starts a chunk at every heading and keeps the heading text in it', function () {
    $path = docxFixture([
        ['heading', 'Albums'], ['paragraph', 'Anna loves Kind of Blue.'],
        ['heading', 'Places'], ['paragraph', 'Anna lives in Utrecht.'], ['paragraph', 'She moved in 2020.'],
        ['heading', 'Plans'], ['paragraph', 'A trip to Lisbon.'],
    ]);

    $chunks = (new DocxSplitter(2000))->split($path);

    expect($chunks)->toHaveCount(3)
        ->and(array_map(fn ($c) => $c->position, $chunks))->toBe([1, 2, 3])
        ->and(array_map(fn ($c) => $c->heading, $chunks))->toBe(['Albums', 'Places', 'Plans'])
        ->and($chunks[1]->text)->toBe("Places\n\nAnna lives in Utrecht.\n\nShe moved in 2020.");
});

it('splits a document without headings per paragraph', function () {
    $path = docxFixture([['paragraph', 'First paragraph.'], ['paragraph', 'Second paragraph.'], ['paragraph', '   '], ['paragraph', 'Third paragraph.']]);

    $chunks = (new DocxSplitter(2000))->split($path);

    expect(array_map(fn ($c) => $c->text, $chunks))->toBe(['First paragraph.', 'Second paragraph.', 'Third paragraph.'])
        ->and(array_map(fn ($c) => $c->heading, $chunks))->toBe([null, null, null])
        ->and(array_map(fn ($c) => $c->position, $chunks))->toBe([1, 2, 3]);
});

it('never returns a chunk over the maximum, splitting on paragraphs and then sentences', function () {
    $sentences = implode(' ', array_fill(0, 12, 'This is one sentence of moderate length.'));
    $path = docxFixture([
        ['heading', 'Long'], ['paragraph', 'Short intro.'], ['paragraph', $sentences],
    ]);

    $chunks = (new DocxSplitter(100))->split($path);

    expect(count($chunks))->toBeGreaterThan(2)
        ->and(collect($chunks)->every(fn ($c) => mb_strlen($c->text) <= 100))->toBeTrue()
        ->and(array_map(fn ($c) => $c->position, $chunks))->toBe(range(1, count($chunks)))
        ->and(collect($chunks)->every(fn ($c) => $c->heading === 'Long'))->toBeTrue();
});

it('cuts a single word longer than the maximum', function () {
    $path = docxFixture([['paragraph', str_repeat('x', 250)]]);

    $chunks = (new DocxSplitter(100))->split($path);

    expect(collect($chunks)->every(fn ($c) => mb_strlen($c->text) <= 100))->toBeTrue()
        ->and(implode('', array_map(fn ($c) => $c->text, $chunks)))->toBe(str_repeat('x', 250));
});

it('throws a named error for a file that is not a docx', function () {
    $path = tempnam(sys_get_temp_dir(), 'bad').'.docx';
    file_put_contents($path, 'not a word document');

    (new DocxSplitter(2000))->split($path);
})->throws(InvalidDocxFile::class);

it('throws a named error for a docx without text', function () {
    (new DocxSplitter(2000))->split(docxFixture([['paragraph', '  ']]));
})->throws(InvalidDocxFile::class);
