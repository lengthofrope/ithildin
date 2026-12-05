<?php

namespace App\Imports\Word;

use Illuminate\Container\Attributes\Config;
use PhpOffice\PhpWord\Element\AbstractElement;
use PhpOffice\PhpWord\Element\Cell;
use PhpOffice\PhpWord\Element\TextBreak;
use PhpOffice\PhpWord\Element\Title;
use PhpOffice\PhpWord\IOFactory;
use Throwable;

/**
 * Splits a Word document into note-sized chunks: one per heading, or one per paragraph when there are no headings, none over the maximum length.
 */
class DocxSplitter
{
    /**
     * @param int $maxChars the longest chunk that may be returned, in characters
     */
    public function __construct(#[Config('ithildin.word_import.max_chars')] private readonly int $maxChars)
    {
    }

    /**
     * Read the document and return its chunks in order, numbered from 1.
     *
     * @return list<DocxChunk>
     *
     * @throws InvalidDocxFile when the file cannot be read as a Word document or holds no text
     */
    public function split(string $path): array
    {
        $blocks = $this->blocks($path);
        $chunks = [];

        foreach ($this->groups($blocks) as $group) {
            foreach ($this->pack($group['paragraphs']) as $text) {
                $chunks[] = new DocxChunk(count($chunks) + 1, $group['heading'], $text);
            }
        }

        if ($chunks === []) {
            throw new InvalidDocxFile('The document holds no text.');
        }

        return $chunks;
    }

    /**
     * The non-empty top-level blocks of the document as heading or paragraph text.
     *
     * @return list<array{heading: bool, text: string}>
     */
    private function blocks(string $path): array
    {
        try {
            $document = IOFactory::load($path, 'Word2007');
        } catch (Throwable $failure) {
            throw new InvalidDocxFile('The file is not a readable Word document.', 0, $failure);
        }

        $blocks = [];

        foreach ($document->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                $text = trim($this->textOf($element));

                if ($text !== '') {
                    $blocks[] = ['heading' => $element instanceof Title, 'text' => $text];
                }
            }
        }

        return $blocks;
    }

    /**
     * The plain text of an element, reaching into text runs, table cells and list items; line breaks and the paragraphs of a cell become spaces.
     */
    private function textOf(mixed $element): string
    {
        if (is_string($element)) {
            return $element;
        }

        if ($element instanceof AbstractElement && method_exists($element, 'getRows')) {
            return implode(' ', array_map(fn ($row) => $this->textOf($row), $element->getRows()));
        }

        if (method_exists($element, 'getCells')) {
            return implode(' ', array_map(fn ($cell) => $this->textOf($cell), $element->getCells()));
        }

        if ($element instanceof TextBreak) {
            return ' ';
        }

        if ($element instanceof Cell) {
            return implode(' ', array_map(fn ($child) => $this->textOf($child), $element->getElements()));
        }

        if (method_exists($element, 'getElements')) {
            return implode('', array_map(fn ($child) => $this->textOf($child), $element->getElements()));
        }

        return method_exists($element, 'getText') ? $this->textOf($element->getText()) : '';
    }

    /**
     * Group the blocks: each heading with the paragraphs below it, or every paragraph alone when the document has no heading.
     *
     * @param list<array{heading: bool, text: string}> $blocks
     *
     * @return list<array{heading: string|null, paragraphs: list<string>}>
     */
    private function groups(array $blocks): array
    {
        $hasHeadings = in_array(true, array_column($blocks, 'heading'), true);
        $groups = [];

        foreach ($blocks as $block) {
            if (! $hasHeadings) {
                $groups[] = ['heading' => null, 'paragraphs' => [$block['text']]];

                continue;
            }

            if ($block['heading'] || $groups === []) {
                $groups[] = ['heading' => $block['heading'] ? $block['text'] : null, 'paragraphs' => []];
            }

            $groups[array_key_last($groups)]['paragraphs'][] = $block['text'];
        }

        return $groups;
    }

    /**
     * Join the paragraphs into texts of at most the maximum length, breaking on paragraph, then sentence, then character boundaries.
     *
     * @param list<string> $paragraphs
     *
     * @return list<string>
     */
    private function pack(array $paragraphs): array
    {
        $texts = [];
        $current = '';

        foreach ($this->units($paragraphs) as $unit) {
            $candidate = $current === '' ? $unit['text'] : $current.$unit['separator'].$unit['text'];

            if (mb_strlen($candidate) <= $this->maxChars) {
                $current = $candidate;

                continue;
            }

            if ($current !== '') {
                $texts[] = $current;
            }

            $current = $unit['text'];
        }

        if ($current !== '') {
            $texts[] = $current;
        }

        return $texts;
    }

    /**
     * The paragraphs as units that each fit the maximum: whole paragraphs, or the sentences of a long one, or slices of a long sentence.
     *
     * @param list<string> $paragraphs
     *
     * @return list<array{text: string, separator: string}>
     */
    private function units(array $paragraphs): array
    {
        $units = [];

        foreach ($paragraphs as $paragraph) {
            if (mb_strlen($paragraph) <= $this->maxChars) {
                $units[] = ['text' => $paragraph, 'separator' => "\n\n"];

                continue;
            }

            $separator = "\n\n";

            foreach (preg_split('/(?<=[.!?])\s+/u', $paragraph, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sentence) {
                foreach (mb_str_split($sentence, $this->maxChars) as $slice) {
                    $units[] = ['text' => $slice, 'separator' => $separator];
                    $separator = ' ';
                }
            }
        }

        return $units;
    }
}
