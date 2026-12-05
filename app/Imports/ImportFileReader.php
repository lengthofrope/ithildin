<?php

namespace App\Imports;

use Generator;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\BaseReader;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * Reads CSV and XLSX files: sheet names, headers, a preview and every data row of one sheet.
 */
class ImportFileReader
{
    private const PREVIEW_ROWS = 10;

    private const BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    private const DATE_FORMAT = 'Y-m-d';

    private const DATE_TIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param int $chunkSize spreadsheet rows loaded into memory at a time
     */
    public function __construct(private readonly int $chunkSize = 1000)
    {
    }

    /**
     * Return the sheet names of the file; a CSV has one sheet.
     *
     * @return list<string>
     */
    public function sheetNames(string $path): array
    {
        $reader = $this->reader($path);

        return array_values($reader->listWorksheetNames($path));
    }

    /**
     * Return the non-empty header names of the sheet, the first one when none is given.
     *
     * @return list<string>
     */
    public function headers(string $path, ?string $sheet = null): array
    {
        foreach ($this->cells($path, $sheet) as $cells) {
            return array_values($this->headerMap($cells));
        }

        return [];
    }

    /**
     * Return the first rows of the sheet keyed by header.
     *
     * @return list<array<string, string>>
     */
    public function preview(string $path, ?string $sheet = null): array
    {
        $rows = [];

        foreach ($this->rows($path, $sheet) as $row) {
            $rows[] = $row;

            if (count($rows) === self::PREVIEW_ROWS) {
                break;
            }
        }

        return $rows;
    }

    /**
     * Yield every non-empty data row keyed by header, indexed by its row number in the sheet.
     *
     * @return Generator<int, array<string, string>>
     */
    public function rows(string $path, ?string $sheet = null): Generator
    {
        $headers = null;

        foreach ($this->cells($path, $sheet) as $number => $cells) {
            if ($headers === null) {
                $headers = $this->headerMap($cells);

                continue;
            }

            $row = [];

            foreach ($headers as $column => $header) {
                $row[$header] = $this->text($cells[$column] ?? null);
            }

            if (array_filter($row, fn (string $value) => $value !== '') !== []) {
                yield $number => $row;
            }
        }
    }

    /**
     * Map the column index of every named header to its name; a repeated name gets a counter, so no column is lost.
     *
     * @param list<mixed> $cells
     *
     * @return array<int, string>
     */
    private function headerMap(array $cells): array
    {
        $headers = [];
        $seen = [];

        foreach ($cells as $column => $cell) {
            $name = $this->text($cell);

            if ($name === '') {
                continue;
            }

            $seen[$name] = ($seen[$name] ?? 0) + 1;
            $headers[$column] = $seen[$name] === 1 ? $name : "{$name} ({$seen[$name]})";
        }

        return $headers;
    }

    /**
     * Yield the raw cell values of every row of the sheet, indexed by its row number, the header row first.
     *
     * @return Generator<int, list<mixed>>
     */
    private function cells(string $path, ?string $sheet): Generator
    {
        $reader = $this->reader($path);

        if ($reader instanceof Csv) {
            yield from $this->csvCells($path);

            return;
        }

        yield from $this->spreadsheetCells($reader, $path, $sheet);
    }

    /**
     * Stream the records of a CSV file one at a time, without its byte order mark, split on the comma, semicolon or tab the header holds most.
     *
     * @return Generator<int, list<string|null>>
     */
    private function csvCells(string $path): Generator
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new RuntimeException("The file {$path} could not be opened.");
        }

        try {
            if (fread($handle, 3) !== self::BYTE_ORDER_MARK) {
                rewind($handle);
            }

            $delimiter = $this->delimiter($handle);
            $number = 0;

            while (($record = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
                yield ++$number => $record;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Pick the delimiter from the first line: the most frequent of comma, semicolon and tab, a comma on a tie; the handle is left where it was.
     *
     * @param resource $handle
     */
    private function delimiter($handle): string
    {
        $position = ftell($handle);
        $line = (string) fgets($handle);
        fseek($handle, $position);

        $counts = [',' => substr_count($line, ','), ';' => substr_count($line, ';'), "\t" => substr_count($line, "\t")];

        return array_search(max($counts), $counts, true);
    }

    /**
     * Yield the rows of one sheet of a spreadsheet file, loading them a chunk at a time and releasing every chunk before the next, so a large sheet never sits in memory whole.
     *
     * @return Generator<int, list<mixed>>
     */
    private function spreadsheetCells(BaseReader $reader, string $path, ?string $sheet): Generator
    {
        $info = $this->sheetInfo($reader, $path, $sheet);
        $reader->setLoadSheetsOnly($info['worksheetName']);

        for ($first = 1; $first <= $info['totalRows']; $first += $this->chunkSize) {
            $last = min($first + $this->chunkSize - 1, $info['totalRows']);
            $reader->setReadFilter(new RowChunkFilter($first, $last));
            $spreadsheet = $reader->load($path);

            try {
                $chunk = $this->values($spreadsheet->getSheet(0), $first, $last);
            } finally {
                $spreadsheet->disconnectWorksheets();
                unset($spreadsheet);
            }

            yield from $chunk;
        }
    }

    /**
     * Return the name and row count of the named sheet, or of the first sheet when none is given.
     *
     * @return array{worksheetName: string, totalRows: int}
     */
    private function sheetInfo(BaseReader $reader, string $path, ?string $sheet): array
    {
        foreach ($reader->listWorksheetInfo($path) as $info) {
            if ($sheet === null || $info['worksheetName'] === $sheet) {
                return $info;
            }
        }

        throw new RuntimeException("The file has no sheet named {$sheet}.");
    }

    /**
     * Read every cell of the given rows of the worksheet, keyed by row number: the stored result of a formula and a date cell as a date, without other formatting; rows past the last loaded cell are skipped.
     *
     * @return array<int, list<mixed>>
     */
    private function values(Worksheet $worksheet, int $firstRow, int $lastRow): array
    {
        $rows = [];
        $highestRow = $worksheet->getHighestRow();

        if ($firstRow > $highestRow) {
            return $rows;
        }

        foreach ($worksheet->getRowIterator($firstRow, min($lastRow, $highestRow)) as $row) {
            $cells = [];

            foreach ($row->getCellIterator() as $cell) {
                $cells[] = $this->cellValue($cell);
            }

            $rows[$row->getRowIndex()] = $cells;
        }

        return $rows;
    }

    /**
     * Return the value of one cell: a formula's last calculated result, a date as Y-m-d (with the time when it has one), anything else as stored.
     */
    private function cellValue(Cell $cell): mixed
    {
        $value = $cell->isFormula() ? $cell->getOldCalculatedValue() ?? $cell->getCalculatedValue() : $cell->getValue();

        if (is_numeric($value) && ! is_string($value) && Date::isDateTime($cell, $value)) {
            $date = Date::excelToDateTimeObject((float) $value);

            return $date->format($date->format('H:i:s') === '00:00:00' ? self::DATE_FORMAT : self::DATE_TIME_FORMAT);
        }

        return $value;
    }

    /**
     * Create the PhpSpreadsheet reader that matches the file; it reads XLSX number formats, so dates are recognised.
     */
    private function reader(string $path): BaseReader
    {
        $reader = IOFactory::createReaderForFile($path);

        if (! $reader instanceof BaseReader) {
            throw new RuntimeException("The file {$path} has no supported reader.");
        }

        return $reader;
    }

    /**
     * Turn a cell value into trimmed text.
     */
    private function text(mixed $value): string
    {
        return $value === null ? '' : trim((string) $value);
    }
}
