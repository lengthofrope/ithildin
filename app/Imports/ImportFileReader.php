<?php

namespace App\Imports;

use Generator;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Reads CSV and XLSX files: sheet names, headers, a preview and every data row of one sheet.
 */
class ImportFileReader
{
    private const PREVIEW_ROWS = 10;

    private const DATE_FORMAT = 'Y-m-d';

    private const DATE_TIME_FORMAT = 'Y-m-d H:i:s';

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
        return array_values($this->headerMap($this->grid($path, $sheet)));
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
        $grid = $this->grid($path, $sheet);
        $headers = $this->headerMap($grid);

        foreach (array_slice($grid, 1, null, true) as $index => $cells) {
            $row = [];

            foreach ($headers as $column => $header) {
                $row[$header] = $this->text($cells[$column] ?? null);
            }

            if (array_filter($row, fn (string $value) => $value !== '') !== []) {
                yield $index + 1 => $row;
            }
        }
    }

    /**
     * Map the column index of every named header to its name; a repeated name gets a counter, so no column is lost.
     *
     * @param list<list<mixed>> $grid
     *
     * @return array<int, string>
     */
    private function headerMap(array $grid): array
    {
        $headers = [];
        $seen = [];

        foreach ($grid[0] ?? [] as $column => $cell) {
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
     * Load one sheet as a list of rows of raw cell values, releasing the spreadsheet afterwards so repeated reads do not accumulate in memory.
     *
     * @return list<list<mixed>>
     */
    private function grid(string $path, ?string $sheet): array
    {
        $reader = $this->reader($path);

        if ($sheet !== null && ! $reader instanceof Csv) {
            $reader->setLoadSheetsOnly($sheet);
        }

        $spreadsheet = $reader->load($path);

        try {
            return $this->values($spreadsheet->getSheet(0));
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    /**
     * Read every cell of the worksheet: the stored result of a formula and a date cell as a date, without other formatting.
     *
     * @return list<list<mixed>>
     */
    private function values(Worksheet $worksheet): array
    {
        $grid = [];

        foreach ($worksheet->getRowIterator() as $row) {
            $cells = [];

            foreach ($row->getCellIterator() as $cell) {
                $cells[] = $this->cellValue($cell);
            }

            $grid[] = $cells;
        }

        return $grid;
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
     * Create a reader for the file that keeps CSV values as text and reads XLSX number formats, so dates are recognised.
     */
    private function reader(string $path): IReader
    {
        $reader = IOFactory::createReaderForFile($path);

        if ($reader instanceof Csv) {
            $reader->setReadDataOnly(true);
            $reader->setValueBinder(new StringValueBinder());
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
