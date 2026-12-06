<?php

namespace App\Imports\Suggestion;

use App\Models\ImportBatch;
use App\Models\ImportPreset;

/**
 * Recognises a saved preset of the realm from the headers of an uploaded file.
 */
class PresetRecognition
{
    /**
     * The preset whose mapped headers all occur in the file; the one mapping the most headers wins, then the newest.
     */
    public function for(ImportBatch $batch): ?ImportPreset
    {
        $headers = array_keys($batch->rows()->orderBy('row_number')->value('data') ?? []);
        $best = null;
        $bestCount = 0;

        $presets = ImportPreset::where('realm_id', $batch->realm_id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        foreach ($presets as $preset) {
            $mapped = array_keys($preset->mapping['columns'] ?? []);

            if ($mapped === [] || array_diff($mapped, $headers) !== []) {
                continue;
            }

            if (count($mapped) > $bestCount) {
                $best = $preset;
                $bestCount = count($mapped);
            }
        }

        return $best;
    }
}
