<?php

namespace App\Imports\Suggestion;

use App\Imports\ImportPresets;
use App\Imports\InvalidImportMapping;
use App\Models\ImportBatch;

/**
 * Starts the mapping suggestion of an uploaded batch: a preset that fits its headers is applied, otherwise one suggestion job is queued.
 */
class MappingSuggestions
{
    /**
     * @param PresetRecognition $recognition finds the realm preset that fits the file
     * @param ImportPresets $presets applies a preset to a batch
     */
    public function __construct(
        private readonly PresetRecognition $recognition,
        private readonly ImportPresets $presets,
    ) {
    }

    /**
     * Apply the recognised preset and store status recognised, or queue a suggestion when none fits.
     */
    public function begin(ImportBatch $batch): void
    {
        $preset = $this->recognition->for($batch);

        if ($preset !== null) {
            try {
                $this->presets->apply($preset, $batch);
                $batch->update([
                    'mapping_suggestion' => ['preset_id' => $preset->id, 'preset_name' => $preset->name],
                    'mapping_suggestion_status' => MappingSuggestionStatus::Recognised,
                    'mapping_suggestion_reason' => null,
                ]);

                return;
            } catch (InvalidImportMapping) {
            }
        }

        $this->queue($batch);
    }

    /**
     * Mark the batch queued and dispatch the suggestion job, unless one is already queued or running.
     */
    public function queue(ImportBatch $batch): void
    {
        $open = [MappingSuggestionStatus::Queued, MappingSuggestionStatus::Running];

        if (in_array($batch->mapping_suggestion_status, $open, true)) {
            return;
        }

        $batch->update(['mapping_suggestion_status' => MappingSuggestionStatus::Queued, 'mapping_suggestion_reason' => null]);
        SuggestImportMapping::dispatch($batch->id);
    }
}
