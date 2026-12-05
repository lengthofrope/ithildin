<?php

namespace App\Imports;

use Generator;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Reads CSV and XLSX files: sheet names, headers, a preview and every data row of one sheet.
 */
class ImportFileReader
{
    private const PREVIEW_ROWS = 10;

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
     * Map the column index of every named header to its name.
     *
     * @param list<list<mixed>> $grid
     *
     * @return array<int, string>
     */
    private function headerMap(array $grid): array
    {
        $headers = [];

        foreach ($grid[0] ?? [] as $column => $cell) {
            $name = $this->text($cell);

            if ($name !== '') {
                $headers[$column] = $name;
            }
        }

        return $headers;
    }

    /**
     * Load one sheet as a list of rows of raw cell values.
     *
     * @return list<list<mixed>>
     */
    private function grid(string $path, ?string $sheet): array
    {
        $reader = $this->reader($path);

        if ($sheet !== null && ! $reader instanceof Csv) {
            $reader->setLoadSheetsOnly($sheet);
        }

        $worksheet = $reader->load($path)->getSheet(0);

        return $this->values($worksheet);
    }

    /**
     * Read every cell of the worksheet without calculation or formatting.
     *
     * @return list<list<mixed>>
     */
    private function values(Worksheet $worksheet): array
    {
        return $worksheet->toArray(null, false, false, false);
    }

    /**
     * Create a reader for the file that keeps CSV values as text.
     */
    private function reader(string $path): IReader
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);

        if ($reader instanceof Csv) {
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
