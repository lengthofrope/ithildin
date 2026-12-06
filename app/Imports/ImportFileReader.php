<?php

namespace App\Imports;

use DateInterval;
use DateTimeInterface;
use Generator;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Reader\XLSX\Sheet;
use RuntimeException;

/**
 * Reads CSV and XLSX files: sheet names, headers, a preview and every data row of one sheet. Both are streamed row by row,
 * so the memory a read takes does not grow with the size of the file.
 */
class ImportFileReader
{
    private const PREVIEW_ROWS = 10;

    private const BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    private const DATE_FORMAT = 'Y-m-d';

    private const DATE_TIME_FORMAT = 'Y-m-d H:i:s';

    private const TIME_FORMAT = '%H:%I:%S';

    private const CSV_SHEET = 'Worksheet';

    private const ZIP_SIGNATURE = "PK\x03\x04";

    /**
     * Return the sheet names of the file; a CSV has one sheet, named Worksheet.
     *
     * @return list<string>
     */
    public function sheetNames(string $path): array
    {
        if (! $this->isSpreadsheet($path)) {
            return [self::CSV_SHEET];
        }

        $names = [];

        foreach ($this->sheets($path) as $sheet) {
            $names[] = $sheet->getName();
        }

        return $names;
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
        if ($this->isSpreadsheet($path)) {
            yield from $this->spreadsheetCells($path, $sheet);

            return;
        }

        yield from $this->csvCells($path);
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
     * Stream the rows of one sheet of an XLSX file, the first sheet when none is given, keyed by their row number in the sheet, each row keyed by column index; a row without cells is yielded empty, so the numbers stay true.
     *
     * @return Generator<int, list<mixed>>
     *
     * @throws RuntimeException when the file has no sheet with the name
     */
    private function spreadsheetCells(string $path, ?string $sheet): Generator
    {
        foreach ($this->sheets($path) as $candidate) {
            if ($sheet !== null && $candidate->getName() !== $sheet) {
                continue;
            }

            foreach ($candidate->getRowIterator() as $number => $row) {
                yield $number => array_map(fn (Cell $cell): mixed => $this->cellValue($cell), $row->cells);
            }

            return;
        }

        throw new RuntimeException("The file has no sheet named {$sheet}.");
    }

    /**
     * Open the XLSX file and yield its sheets in order; the file is closed when the caller stops reading.
     *
     * @return Generator<int, Sheet>
     */
    private function sheets(string $path): Generator
    {
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));
        $reader->open($path);

        try {
            yield from $reader->getSheetIterator();
        } finally {
            $reader->close();
        }
    }

    /**
     * Return the value of one cell: a formula's last calculated result, a date as Y-m-d (with the time when it has one), a duration as H:i:s, anything else as stored.
     */
    private function cellValue(Cell $cell): mixed
    {
        $value = $cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue();

        if ($value instanceof DateTimeInterface) {
            return $value->format($value->format('H:i:s') === '00:00:00' ? self::DATE_FORMAT : self::DATE_TIME_FORMAT);
        }

        if ($value instanceof DateInterval) {
            return $value->format(self::TIME_FORMAT);
        }

        return $value;
    }

    /**
     * Whether the file is an XLSX (a zip archive) rather than a CSV, judged by its first bytes.
     */
    private function isSpreadsheet(string $path): bool
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new RuntimeException("The file {$path} could not be opened.");
        }

        try {
            return fread($handle, strlen(self::ZIP_SIGNATURE)) === self::ZIP_SIGNATURE;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Turn a cell value into trimmed text.
     */
    private function text(mixed $value): string
    {
        return $value === null ? '' : trim((string) $value);
    }
}
