<?php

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
