<?php

use App\Imports\Word\ChunkPacker;
use App\Imports\Word\InvalidDocumentFile;
use App\Imports\Word\PdfSplitter;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeoutException;
use Symfony\Component\Process\Process as SymfonyProcess;

/**
 * The path of a PDF fixture.
 */
function pdfFixture(string $name): string
{
    return __DIR__.'/../../../Fixtures/imports/'.$name;
}

it('returns the chunks of a two-page PDF in page order without one spanning both pages', function () {
    $chunks = (new PdfSplitter(new ChunkPacker(2000)))->split(pdfFixture('two-pages.pdf'));

    expect(array_map(fn ($c) => $c->text, $chunks))->toBe([
        'Anna lives in Utrecht and works at the international office of a small record label.'."\n\n".'She moved there in 2020.',
        'Plans for next year include a trip to Lisbon.',
    ])
        ->and(array_map(fn ($c) => $c->position, $chunks))->toBe([1, 2])
        ->and(array_map(fn ($c) => $c->heading, $chunks))->toBe([null, null]);
});

it('joins a line broken after a hyphen without the hyphen and other lines with a space', function () {
    Process::fake(['*' => Process::result("A word split inter-\nnational and a well-\nKnown name\non two lines.\n\nSecond  paragraph.\n\f")]);

    $chunks = (new PdfSplitter(new ChunkPacker(2000)))->split(pdfFixture('two-pages.pdf'));

    expect($chunks[0]->text)->toBe("A word split international and a well- Known name on two lines.\n\nSecond paragraph.");
});

it('drops control characters and invalid UTF-8 bytes from the pdftotext output', function () {
    Process::fake(['*' => Process::result("Null\x00 byte and bad\xFF byte.\n\f")]);

    $chunks = (new PdfSplitter(new ChunkPacker(2000)))->split(pdfFixture('two-pages.pdf'));

    expect($chunks[0]->text)->toBe('Null byte and bad? byte.')
        ->and(mb_check_encoding($chunks[0]->text, 'UTF-8'))->toBeTrue();
});

it('runs pdftotext with the path as an argument and a timeout of 60 seconds', function () {
    Process::fake(['*' => Process::result("Text.\n\f")]);

    (new PdfSplitter(new ChunkPacker(2000)))->split('/tmp/a file; rm -rf.pdf');

    Process::assertRan(fn ($process) => $process->command === ['pdftotext', '-enc', 'UTF-8', '-eol', 'unix', '/tmp/a file; rm -rf.pdf', '-']
        && $process->timeout === 60);
});

it('packs a page longer than the maximum into several chunks numbered across the document', function () {
    $chunks = (new PdfSplitter(new ChunkPacker(60)))->split(pdfFixture('two-pages.pdf'));

    expect(count($chunks))->toBeGreaterThan(2)
        ->and(array_map(fn ($c) => $c->position, $chunks))->toBe(range(1, count($chunks)))
        ->and(max(array_map(fn ($c) => mb_strlen($c->text), $chunks)))->toBeLessThanOrEqual(60)
        ->and(end($chunks)->text)->toBe('Plans for next year include a trip to Lisbon.');
});

it('refuses a PDF without a text layer', function () {
    (new PdfSplitter(new ChunkPacker(2000)))->split(pdfFixture('image-only.pdf'));
})->throws(InvalidDocumentFile::class, 'The PDF holds no text; scanned PDFs are not supported.');

it('refuses an encrypted PDF', function () {
    (new PdfSplitter(new ChunkPacker(2000)))->split(pdfFixture('encrypted.pdf'));
})->throws(InvalidDocumentFile::class, 'The file is not a readable PDF.');

it('refuses a text file named .pdf', function () {
    $base = tempnam(sys_get_temp_dir(), 'pdf');
    $path = $base.'.pdf';
    file_put_contents($path, 'Just some text.');

    try {
        (new PdfSplitter(new ChunkPacker(2000)))->split($path);
    } finally {
        unlink($path);
        unlink($base);
    }
})->throws(InvalidDocumentFile::class, 'The file is not a readable PDF.');

it('refuses a PDF that takes too long to read', function () {
    Process::fake(fn () => throw new ProcessTimedOutException(
        new SymfonyTimeoutException(new SymfonyProcess(['pdftotext']), SymfonyTimeoutException::TYPE_GENERAL),
        Process::result(),
    ));

    (new PdfSplitter(new ChunkPacker(2000)))->split(pdfFixture('two-pages.pdf'));
})->throws(InvalidDocumentFile::class, 'The PDF took too long to read.');
