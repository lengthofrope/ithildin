<?php

namespace App\Imports;

use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Lets a spreadsheet reader load only the cells of one block of rows, so a large sheet is read a chunk at a time.
 */
readonly class RowChunkFilter implements IReadFilter
{
    /**
     * @param int $firstRow the first row number to load
     * @param int $lastRow the last row number to load
     */
    public function __construct(private int $firstRow, private int $lastRow)
    {
    }

    /**
     * Load the cell only when its row lies within the chunk.
     */
    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
    {
        return $row >= $this->firstRow && $row <= $this->lastRow;
    }
}
