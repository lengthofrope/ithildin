<?php

namespace App\Imports\Word;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;

/**
 * Splits a text PDF into note-sized chunks: pages are read with pdftotext, and no chunk spans two pages.
 */
class PdfSplitter
{
    private const TIMEOUT_SECONDS = 60;

    /**
     * @param ChunkPacker $packer breaks the paragraphs of a page into texts within the maximum length
     */
    public function __construct(private readonly ChunkPacker $packer)
    {
    }

    /**
     * Read the PDF and return its chunks in page order, numbered from 1.
     *
     * @return list<DocumentChunk>
     *
     * @throws InvalidDocumentFile when the file is not a readable PDF, takes too long to read or holds no text
     */
    public function split(string $path): array
    {
        $chunks = [];

        foreach (explode("\f", $this->extract($path)) as $page) {
            foreach ($this->packer->pack($this->paragraphs($page)) as $text) {
                $chunks[] = new DocumentChunk(count($chunks) + 1, null, $text);
            }
        }

        if ($chunks === []) {
            throw new InvalidDocumentFile('The PDF holds no text; scanned PDFs are not supported.');
        }

        return $chunks;
    }

    /**
     * The text of the whole PDF with a form feed after every page, as valid UTF-8 without control characters other than line and page breaks.
     *
     * @throws InvalidDocumentFile when pdftotext fails or times out
     */
    private function extract(string $path): string
    {
        try {
            $result = Process::timeout(self::TIMEOUT_SECONDS)->run(['pdftotext', '-enc', 'UTF-8', '-eol', 'unix', $path, '-']);
        } catch (ProcessTimedOutException $failure) {
            throw new InvalidDocumentFile('The PDF took too long to read.', 0, $failure);
        }

        if ($result->failed()) {
            throw new InvalidDocumentFile('The file is not a readable PDF.');
        }

        return preg_replace('/[\x00-\x08\x0B\x0E-\x1F\x7F]/', '', mb_scrub($result->output(), 'UTF-8')) ?? '';
    }

    /**
     * The non-empty paragraphs of a page, each as one line of text.
     *
     * @return list<string>
     */
    private function paragraphs(string $page): array
    {
        $paragraphs = [];

        foreach (preg_split('/\n\s*\n/', $page) ?: [] as $block) {
            $text = $this->joinLines(explode("\n", $block));

            if ($text !== '') {
                $paragraphs[] = $text;
            }
        }

        return $paragraphs;
    }

    /**
     * Join the lines of a paragraph: a hyphen at the end of a line before a lowercase start is dropped, other line breaks become spaces.
     *
     * @param list<string> $lines
     */
    private function joinLines(array $lines): string
    {
        $text = '';

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $text = match (true) {
                $text === '' => $line,
                preg_match('/\p{L}-$/u', $text) === 1 && preg_match('/^\p{Ll}/u', $line) === 1 => substr($text, 0, -1).$line,
                default => $text.' '.$line,
            };
        }

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
