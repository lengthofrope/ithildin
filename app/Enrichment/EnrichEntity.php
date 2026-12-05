<?php

namespace App\Enrichment;

use App\Enrichment\Exceptions\ExternalIdMalformed;
use App\Enrichment\Exceptions\ExternalIdUnknown;
use App\Enrichment\Exceptions\LocalBudgetSpent;
use App\Enrichment\Exceptions\SourceInactive;
use App\Enrichment\Exceptions\SourceRateLimited;
use App\Enrichment\Exceptions\SourceRefused;
use App\Enrichment\Exceptions\SourceResponseInvalid;
use App\Enrichment\Exceptions\SourceUnavailable;
use App\Models\Enrichment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Queued job that claims one stored enrichment and runs it: a timeout, an unreachable source or a 429 is retried with the backoff,
 * a spent local budget waits without counting as an attempt, and every other source failure ends the row without retry; a failed run never writes.
 */
class EnrichEntity implements ShouldQueue
{
    use Queueable;

    /**
     * Releases are unlimited, because the attempts that count are kept on the row.
     */
    public int $tries = 0;

    /**
     * An exception the job does not handle fails it at once.
     */
    public int $maxExceptions = 1;

    /**
     * @param int $enrichmentId the enrichments row to run
     */
    public function __construct(public readonly int $enrichmentId)
    {
        $this->onQueue('enrichment');
        $this->afterCommit();
    }

    /**
     * Claim the row (queued to running; a running row only when the queue delivers this job again after its worker died, any other status means another job has it or it is finished) and enrich it.
     */
    public function handle(Enricher $enricher): void
    {
        $claimable = $this->attempts() > 1 ? [EnrichmentStatus::Queued, EnrichmentStatus::Running] : [EnrichmentStatus::Queued];
        $claimed = Enrichment::query()
            ->whereKey($this->enrichmentId)
            ->whereIn('status', $claimable)
            ->update(['status' => EnrichmentStatus::Running]);

        if ($claimed === 0) {
            return;
        }

        $enrichment = Enrichment::query()->findOrFail($this->enrichmentId);

        try {
            $enricher->enrich($enrichment);
            $enrichment->increment('attempts');
        } catch (LocalBudgetSpent $wait) {
            $enrichment->update(['status' => EnrichmentStatus::Queued]);
            $this->release($wait->retryAfter ?? 1);
        } catch (SourceRateLimited $failure) {
            $this->retryOrFail($enrichment, $failure->getMessage(), $failure->retryAfter);
        } catch (SourceUnavailable $failure) {
            $this->retryOrFail($enrichment, $failure->getMessage(), null);
        } catch (SourceInactive) {
            $this->finish($enrichment, EnrichmentStatus::Skipped, 'inactive');
        } catch (ExternalIdMalformed|SourceRefused|SourceResponseInvalid $failure) {
            $this->finish($enrichment, EnrichmentStatus::Failed, $failure->getMessage());
        } catch (ExternalIdUnknown $failure) {
            $this->finish($enrichment, EnrichmentStatus::NotFound, $failure->getMessage());
        }
    }

    /**
     * Mark the row failed with the reason when the job failed for a reason it does not handle, unless the row was already finished.
     */
    public function failed(Throwable $failure): void
    {
        Enrichment::query()
            ->whereKey($this->enrichmentId)
            ->whereIn('status', [EnrichmentStatus::Queued, EnrichmentStatus::Running])
            ->update(['status' => EnrichmentStatus::Failed, 'reason' => $failure->getMessage()]);
    }

    /**
     * Count the attempt and queue the row again after the source's wait or the backoff of the attempt; after the last attempt mark it failed.
     */
    private function retryOrFail(Enrichment $enrichment, string $reason, ?int $retryAfter): void
    {
        $backoff = array_values(config('ithildin.enrichment.backoff'));
        $attempts = $enrichment->attempts + 1;

        if ($attempts > count($backoff)) {
            $this->finish($enrichment, EnrichmentStatus::Failed, $reason);

            return;
        }

        $enrichment->update(['status' => EnrichmentStatus::Queued, 'reason' => $reason, 'attempts' => $attempts]);
        $this->release($retryAfter ?? $backoff[$attempts - 1]);
    }

    /**
     * Count the attempt and end the row with the status and reason.
     */
    private function finish(Enrichment $enrichment, EnrichmentStatus $status, string $reason): void
    {
        $enrichment->update(['status' => $status, 'reason' => $reason, 'attempts' => $enrichment->attempts + 1]);
    }
}
