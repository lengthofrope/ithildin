<?php

namespace App\Imports\Word;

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
     * @param ChunkPacker $packer breaks the paragraphs of a group into texts within the maximum length
     */
    public function __construct(private readonly ChunkPacker $packer)
    {
    }

    /**
     * Read the document and return its chunks in order, numbered from 1.
     *
     * @return list<DocumentChunk>
     *
     * @throws InvalidDocumentFile when the file cannot be read as a Word document or holds no text
     */
    public function split(string $path): array
    {
        $blocks = $this->blocks($path);
        $chunks = [];

        foreach ($this->groups($blocks) as $group) {
            foreach ($this->packer->pack($group['paragraphs']) as $text) {
                $chunks[] = new DocumentChunk(count($chunks) + 1, $group['heading'], $text);
            }
        }

        if ($chunks === []) {
            throw new InvalidDocumentFile('The document holds no text.');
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
            throw new InvalidDocumentFile('The file is not a readable Word document.', 0, $failure);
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
}
