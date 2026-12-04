<?php

namespace App\Console\Commands;

use App\Eval\EvalJudgement;
use App\Eval\EvalRunSummary;
use App\Models\EvalRun;
use Illuminate\Console\Command;

/**
 * Prints recall@k and the judgements per question type of an eval run, side by side with another run.
 */
class EvalReportCommand extends Command
{
    protected $signature = 'ithildin:eval-report
        {run : The id of the eval run}
        {other? : The id of a run to compare with}';

    protected $description = 'Print recall and judgements per question type of an eval run, next to another run';

    /**
     * Print each run's header and one table with a recall and a judgements column per run; fails for an unknown run.
     */
    public function handle(): int
    {
        $summaries = [];
        foreach (array_filter([$this->argument('run'), $this->argument('other')], fn (?string $id): bool => $id !== null) as $id) {
            $run = EvalRun::find($id);
            if ($run === null) {
                $this->error("Eval run {$id} does not exist.");

                return self::FAILURE;
            }
            $summaries[] = EvalRunSummary::of($run);
        }

        foreach ($summaries as $summary) {
            array_map($this->line(...), $summary->header());
            $this->line("unjudged {$summary->unjudged}");
            $this->newLine();
        }

        $this->table($this->headers($summaries), $this->rows($summaries));

        return self::SUCCESS;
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
