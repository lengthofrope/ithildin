<?php

use App\Imports\ImportFileReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Write a temporary file with the given contents and return its path.
 */
function tempImportFile(string $name, string $contents): string
{
    $path = sys_get_temp_dir().'/'.uniqid('import-', true).'-'.$name;
    file_put_contents($path, $contents);

    return $path;
}

it('reads headers and the first ten rows of the Discogs fixture', function () {
    $reader = new ImportFileReader();
    $path = base_path('tests/Fixtures/imports/discogs-collection.csv');

    expect($reader->headers($path))->toHaveCount(13)
        ->and($reader->headers($path)[1])->toBe('Artist')
        ->and($reader->preview($path))->toHaveCount(10)
        ->and($reader->preview($path)[0]['Artist'])->toBe('Aurora Vale')
        ->and($reader->preview($path)[0]['release_id'])->toBe('100001');
});

it('iterates every data row with its row number', function () {
    $rows = iterator_to_array((new ImportFileReader())->rows(base_path('tests/Fixtures/imports/discogs-collection.csv')));

    expect($rows)->toHaveCount(40)
        ->and(array_key_first($rows))->toBe(2)
        ->and($rows[2]['Title'])->toBe('Album 1');
});

it('reads quoted newlines inside a field', function () {
    $rows = iterator_to_array((new ImportFileReader())->rows(base_path('tests/Fixtures/imports/discogs-collection.csv')));

    expect($rows[13]['Collection Notes'])->toBe("Signed\nby the artist");
});

it('reads a CSV with a byte order mark and a semicolon delimiter', function () {
    $path = tempImportFile('semi.csv', "\xEF\xBB\xBFArtist;Title\nNova;\"Night; Signals\"\n");
    $reader = new ImportFileReader();

    expect($reader->headers($path))->toBe(['Artist', 'Title'])
        ->and($reader->preview($path))->toBe([['Artist' => 'Nova', 'Title' => 'Night; Signals']]);
});

it('keeps leading zeros in CSV values', function () {
    $path = tempImportFile('zeros.csv', "Id,Name\n007,Bond\n");

    expect((new ImportFileReader())->preview($path)[0]['Id'])->toBe('007');
});

it('skips empty rows', function () {
    $path = tempImportFile('gaps.csv', "Artist,Title\nNova,One\n,\nDelta,Two\n");

    expect(array_keys(iterator_to_array((new ImportFileReader())->rows($path))))->toBe([2, 4]);
});

it('lists the sheet names of an XLSX and reads one sheet', function () {
    $reader = new ImportFileReader();
    $path = base_path('tests/Fixtures/imports/two-sheets.xlsx');

    expect($reader->sheetNames($path))->toBe(['Collection', 'Wishlist'])
        ->and($reader->headers($path, 'Wishlist'))->toBe(['Artist', 'Title'])
        ->and(iterator_to_array($reader->rows($path, 'Wishlist')))->toHaveCount(3)
        ->and($reader->preview($path, 'Collection')[1])->toBe(['Artist' => 'Cobalt Sky', 'Title' => 'Deep Blue', 'Year' => '2004']);
});

it('uses the first sheet when none is given', function () {
    expect((new ImportFileReader())->headers(base_path('tests/Fixtures/imports/two-sheets.xlsx')))->toBe(['Artist', 'Title', 'Year']);
});

it('reports a single sheet for a CSV', function () {
    expect((new ImportFileReader())->sheetNames(base_path('tests/Fixtures/imports/discogs-collection.csv')))->toHaveCount(1);
});

it('reads the calculated value of a formula cell and a date cell as a date in an XLSX', function () {
    expect((new ImportFileReader())->preview(base_path('tests/Fixtures/imports/formulas-and-dates.xlsx'))[0])
        ->toBe(['Title' => 'Kind of Blue', 'Copies' => '3', 'Added' => '2024-03-15']);
});

it('keeps both columns when two headers share a name', function () {
    $path = tempImportFile('dupes.csv', "Artist,Title,Artist\nNova,One,Delta\n");

    expect((new ImportFileReader())->preview($path)[0])->toBe(['Artist' => 'Nova', 'Title' => 'One', 'Artist (2)' => 'Delta']);
});

it('releases the spreadsheet after reading, so repeated reads of a file do not pile up in memory', function () {
    $reader = new ImportFileReader();
    $path = base_path('tests/Fixtures/imports/discogs-collection.csv');
    iterator_to_array($reader->rows($path));
    gc_collect_cycles();
    $before = memory_get_usage();

    for ($read = 0; $read < 20; $read++) {
        iterator_to_array($reader->rows($path));
    }

    gc_collect_cycles();

    expect(memory_get_usage() - $before)->toBeLessThan(1024 * 1024);
});

/**
 * Write a generated CSV of the given number of four-column rows to a temp file and return its path.
 */
function largeReaderCsv(int $rows): string
{
    $path = tempImportFile('large.csv', '');
    $handle = fopen($path, 'w');
    fputcsv($handle, ['Artist', 'Title', 'Released', 'release_id'], escape: '');

    for ($i = 1; $i <= $rows; $i++) {
        fputcsv($handle, ['Artist '.($i % 250), 'Album '.$i, (string) (1950 + $i % 70), (string) (500000 + $i)], escape: '');
    }

    fclose($handle);

    return $path;
}

it('streams the rows of a 5,000-row CSV without holding the file in memory', function () {
    $path = largeReaderCsv(5000);
    $reader = new ImportFileReader();
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();
    $count = 0;

    foreach ($reader->rows($path) as $number => $row) {
        $count++;
    }

    expect($count)->toBe(5000)
        ->and($number)->toBe(5001)
        ->and($row)->toBe(['Artist' => 'Artist 0', 'Title' => 'Album 5000', 'Released' => '1980', 'release_id' => '505000'])
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(1024 * 1024);
});

it('reads a large XLSX sheet row by row, every row once with its row number', function () {
    $path = base_path('tests/Fixtures/imports/large-collection.xlsx');
    $reader = new ImportFileReader();
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();
    $numbers = [];

    foreach ($reader->rows($path, 'Collection') as $number => $row) {
        $numbers[] = $number;
        $last = $row;
    }

    expect($numbers)->toBe(range(2, 3001))
        ->and($last)->toBe(['Artist' => 'Artist 0', 'Title' => 'Album 3000', 'Released' => '2010', 'release_id' => '503000'])
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(4 * 1024 * 1024);
});

it('keeps the row numbers of an XLSX sheet after rows that hold no cells', function () {
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->fromArray([['Artist', 'Title'], ['Nova', 'One']], null, 'A1');
    $sheet->fromArray([['Delta', 'Two'], ['Cobalt', 'Three']], null, 'A7');
    $path = tempImportFile('gap.xlsx', '');
    (new Xlsx($spreadsheet))->save($path);

    expect(iterator_to_array((new ImportFileReader())->rows($path)))->toBe([
        2 => ['Artist' => 'Nova', 'Title' => 'One'],
        7 => ['Artist' => 'Delta', 'Title' => 'Two'],
        8 => ['Artist' => 'Cobalt', 'Title' => 'Three'],
    ]);
});

it('reads the columns of a tab-delimited CSV', function () {
    $path = tempImportFile('tabs.csv', "Artist\tTitle\tNotes\nNova\tNight Signals\tSigned, numbered\n");
    $reader = new ImportFileReader();

    expect($reader->headers($path))->toBe(['Artist', 'Title', 'Notes'])
        ->and($reader->preview($path))->toBe([['Artist' => 'Nova', 'Title' => 'Night Signals', 'Notes' => 'Signed, numbered']]);
});

/**
 * Write an XLSX of the given number of eight-column rows with shared strings, as Excel saves it, and return its path.
 */
function sharedStringsXlsx(int $rows): string
{
    $path = tempImportFile('big.xlsx', '');
    $writer = new OpenSpout\Writer\XLSX\Writer(new OpenSpout\Writer\XLSX\Options(SHOULD_USE_INLINE_STRINGS: false));
    $writer->openToFile($path);
    $writer->addRow(OpenSpout\Common\Entity\Row::fromValues(['Artist', 'Title', 'Label', 'Format', 'Notes', 'Released', 'release_id', 'Rating']));

    for ($row = 1; $row <= $rows; $row++) {
        $writer->addRow(OpenSpout\Common\Entity\Row::fromValues([
            "Artist {$row}", "Album title number {$row}", "Label {$row}", 'Vinyl, LP, Album, Reissue',
            str_repeat("Liner notes for record {$row}. ", 4), 1970 + $row % 50, (string) (500000 + $row), $row % 5,
        ]));
    }

    $writer->close();

    return $path;
}

it('reads a sheet whose XML is far larger than the memory it may use, with every row once', function () {
    $path = sharedStringsXlsx(30000);
    $reader = new ImportFileReader();
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();
    $count = 0;

    foreach ($reader->rows($path) as $number => $row) {
        $count++;
        $last = [$number, $row['Title'], $row['release_id']];
    }

    expect($count)->toBe(30000)
        ->and($last)->toBe([30001, 'Album title number 30000', '530000'])
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(24 * 1024 * 1024);
});
