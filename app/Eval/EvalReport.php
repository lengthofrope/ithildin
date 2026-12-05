<?php

namespace App\Eval;

use App\Extraction\ExtractionMetrics;
use App\Models\EvalRun;
use App\Models\User;

/**
 * The extraction figure of an eval report: how many nodes of the realm's reviewed extractions duplicated an existing name when the run finished.
 */
class EvalReport
{
    /**
     * @param  ExtractionMetrics  $metrics  the one source of extraction figures
     */
    public function __construct(private readonly ExtractionMetrics $metrics) {}

    /**
     * The duplicates among the reviewed extractions of the run's realm that existed when the run finished, as the first global admin sees them; null when the run has not finished, there is no global admin or no reviewed extraction yet.
     */
    public function duplicates(EvalRun $run): ?int
    {
        if ($run->finished_at === null) {
            return null;
        }

        $admin = User::where('is_global_admin', true)->orderBy('id')->first();

        if ($admin === null) {
            return null;
        }

        $result = $this->metrics->forRealm($admin, $run->realm, $run->finished_at);

        return $result->reviewedNotes === 0 ? null : $result->duplicates;
    }

    /**
     * The line that says how the run's duplicates differ from the other run's, or null when either run has no figure.
     */
    public function comparison(EvalRun $run, EvalRun $other): ?string
    {
        $now = $this->duplicates($run);
        $then = $this->duplicates($other);

        if ($now === null || $then === null) {
            return null;
        }

        return sprintf('duplicates %+d against run #%d', $now - $then, $other->id);
    }
}
