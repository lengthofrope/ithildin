<?php

namespace App\Imports\Suggestion;

use App\Models\ImportBatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Queued job that asks the extraction model for the mapping of an uploaded batch and stores the suggestion or the failure; it never touches the mapping, the rows or the graph.
 */
class SuggestImportMapping implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * Seconds one run may take before the worker kills it, from `ithildin.extraction.timeout`.
     */
    public int $timeout;

    /**
     * @param int $batchId the batch to suggest a mapping for
     */
    public function __construct(public readonly int $batchId)
    {
        $this->timeout = (int) config('ithildin.extraction.timeout');
        $this->onConnection('redis-extraction');
        $this->onQueue('extraction');
        $this->afterCommit();
    }

    /**
     * Claim the batch and store what the suggester returns; a batch that is not queued is left alone.
     */
    public function handle(MappingSuggester $suggester): void
    {
        if (! $this->claim()) {
            return;
        }

        $result = $suggester->suggest(ImportBatch::query()->findOrFail($this->batchId));

        if ($result->suggestion !== null) {
            $this->store(['mapping_suggestion' => $result->suggestion, 'mapping_suggestion_status' => MappingSuggestionStatus::Done, 'mapping_suggestion_reason' => null]);

            return;
        }

        $this->fail($result->failure);
    }

    /**
     * Mark the suggestion failed with the reason when the job itself fails.
     */
    public function failed(Throwable $failure): void
    {
        $this->fail($failure->getMessage());
    }

    /**
     * Move queued to running in one conditional update; false when the batch was not queued.
     */
    private function claim(): bool
    {
        return ImportBatch::query()
            ->whereKey($this->batchId)
            ->where('mapping_suggestion_status', MappingSuggestionStatus::Queued->value)
            ->update(['mapping_suggestion_status' => MappingSuggestionStatus::Running->value]) === 1;
    }

    /**
     * Store a failed suggestion with its reason and no suggestion.
     */
    private function fail(?string $reason): void
    {
        $this->store(['mapping_suggestion' => null, 'mapping_suggestion_status' => MappingSuggestionStatus::Failed, 'mapping_suggestion_reason' => $reason]);
    }

    /**
     * Write the outcome on the batch.
     *
     * @param array<string, mixed> $attributes
     */
    private function store(array $attributes): void
    {
        ImportBatch::query()->whereKey($this->batchId)->first()?->update($attributes);
    }
}
