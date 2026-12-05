<?php

namespace App\Extraction;

use App\Models\Extraction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Queued job that runs one extraction on the extraction queue; a timeout or HTTP error is retried with backoff, then the extraction is marked failed.
 */
class ExtractNote implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * Seconds one attempt may run before the worker kills it, from `ithildin.extraction.timeout`.
     */
    public int $timeout;

    /**
     * @param int $extractionId the queued extraction to run
     */
    public function __construct(public readonly int $extractionId)
    {
        $this->timeout = (int) config('ithildin.extraction.timeout');
        $this->onConnection('redis-extraction');
        $this->onQueue('extraction');
        $this->afterCommit();
    }

    /**
     * Seconds to wait before each retry.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    /**
     * No middleware: notes of one realm never wait for each other.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [];
    }

    /**
     * Run the extraction; a failing model call throws so the queue retries.
     */
    public function handle(Extractor $extractor): void
    {
        $extraction = $this->openExtraction();

        if ($extraction !== null) {
            $extractor->extract($extraction->note, $extraction);
        }
    }

    /**
     * Mark the extraction failed with the reason after the last try.
     */
    public function failed(Throwable $failure): void
    {
        $extraction = $this->openExtraction();

        if ($extraction !== null) {
            app(Extractor::class)->fail($extraction, $failure->getMessage());
        }
    }

    /**
     * The extraction while it is still queued or running, or null when it is gone or already finished, so a redelivered job never runs or fails it twice.
     */
    private function openExtraction(): ?Extraction
    {
        $extraction = Extraction::query()->with('note')->find($this->extractionId);

        return $extraction !== null && in_array($extraction->status, [ExtractionStatus::Queued, ExtractionStatus::Running], true) ? $extraction : null;
    }
}
