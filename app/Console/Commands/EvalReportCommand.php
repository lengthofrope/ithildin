<?php

namespace App\Console\Commands;

use App\Eval\EvalJudgement;
use App\Eval\EvalReport;
use App\Eval\EvalRunSummary;
use App\Models\EvalRun;
use Illuminate\Console\Command;

/**
 * Prints recall@k, the judgements per question type and the extraction duplicates of an eval run, side by side with another run.
 */
class EvalReportCommand extends Command
{
    protected $signature = 'ithildin:eval-report
        {run : The id of the eval run}
        {other? : The id of a run to compare with}';

    protected $description = 'Print recall and judgements per question type of an eval run, next to another run';

    /**
     * Print each run's header and one table with a recall and a judgements column per run; without another run the realm's baseline is the comparison, unless the run is the baseline itself; fails for an unknown run.
     */
    public function handle(EvalReport $report): int
    {
        $run = $this->findRun($this->argument('run'));
        if ($run === null) {
            return self::FAILURE;
        }

        $other = $this->argument('other') === null
            ? EvalRun::where('realm_id', $run->realm_id)->where('is_baseline', true)->whereKeyNot($run->id)->first()
            : $this->findRun($this->argument('other'));
        if ($other === null && $this->argument('other') !== null) {
            return self::FAILURE;
        }

        $summaries = array_map(EvalRunSummary::of(...), array_values(array_filter([$run, $other])));

        foreach ($summaries as $summary) {
            array_map($this->line(...), $summary->header());
            $this->line("unjudged {$summary->unjudged}");
            $this->line('extraction duplicates '.($report->duplicates($summary->run) ?? '-'));
            $this->newLine();
        }

        $this->table($this->headers($summaries), $this->rows($summaries));

        if ($other !== null && ($comparison = $report->comparison($run, $other)) !== null) {
            $this->line($comparison);
        }

        return self::SUCCESS;
    }

    /**
     * The run with the given id, or null after printing an error when there is none.
     */
    private function findRun(string $id): ?EvalRun
    {
        $run = EvalRun::findByArgument($id);
        if ($run === null) {
            $this->error("Eval run {$id} does not exist.");
        }

        return $run;
    }

    /**
     * The table headers: the type, then recall and judgements per run.
     *
     * @param  list<EvalRunSummary>  $summaries
     * @return list<string>
     */
    private function headers(array $summaries): array
    {
        $headers = ['Type'];
        foreach ($summaries as $summary) {
            $headers[] = "#{$summary->run->id} Recall@{$summary->run->k}";
            $headers[] = "#{$summary->run->id} Correct / partial / wrong";
        }

        return $headers;
    }

    /**
     * One row per type in order of first appearance across the runs; a type a run has no answers for shows "-".
     *
     * @param  list<EvalRunSummary>  $summaries
     * @return list<list<string>>
     */
    private function rows(array $summaries): array
    {
        $types = array_values(array_unique(array_merge(...array_map(fn (EvalRunSummary $summary): array => array_keys($summary->perType), $summaries))));

        return array_map(function (string $type) use ($summaries): array {
            $row = [$type];
            foreach ($summaries as $summary) {
                $result = $summary->perType[$type] ?? null;
                $row[] = match (true) {
                    $result === null => '-',
                    $result['recall'] === null => 'n/a',
                    default => number_format($result['recall'], 2),
                };
                $row[] = $result === null ? '-' : implode(' / ', array_map(
                    fn (EvalJudgement $judgement): int => $result['judgements'][$judgement->value],
                    EvalJudgement::cases(),
                ));
            }

            return $row;
        }, $types);
    }
}
