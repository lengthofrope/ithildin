<?php

namespace App\Console\Commands;

use App\Eval\EvalRunner;
use App\Eval\EvalRunSummary;
use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\Models\EvalRun;
use App\Models\User;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Runs the eval set against the realm "Eval" and prints recall@k per question type.
 */
class EvalCommand extends Command
{
    protected $signature = 'ithildin:eval {--baseline : Make this run the baseline}
        {--rag : Ask through the RAG answerer instead of the agent}';

    protected $description = 'Run the eval questions through the agent (or RAG with --rag) and store the run';

    /**
     * Run the eval as the first global admin and print the run's settings and recall@k per type; exits non-zero when there is no global admin, no usable model serves a role, the fixture cannot be loaded, a fixture note could not be embedded or a question could not be answered.
     */
    public function handle(EvalRunner $runner): int
    {
        $owner = User::query()->where('is_global_admin', true)->orderBy('id')->first();
        if ($owner === null) {
            $this->error('The eval runs as a global admin; create one with ithildin:create-admin.');

            return self::FAILURE;
        }

        try {
            $run = $runner->run($owner, (bool) $this->option('baseline'), $this->option('rag') ? EvalRunner::MODE_RAG : EvalRunner::MODE_AGENT);
        } catch (ModelNotConfigured | ModelCapabilityMissing | InvalidArgumentException $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        $this->print($run);

        $unembedded = $runner->unembeddedCount($run);
        if ($unembedded > 0) {
            $this->error("{$unembedded} fixture notes could not be embedded, so they could not be retrieved; their errors are on their embedding status.");
        }

        $failed = $run->answers()->whereNotNull('error')->count();
        if ($failed > 0) {
            $this->error("{$failed} questions could not be answered; their errors are stored with the run.");
        }

        return $unembedded > 0 || $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Print the run's id, baseline flag, retrieval settings, models and recall@k per type.
     */
    private function print(EvalRun $run): void
    {
        $summary = EvalRunSummary::of($run);
        array_map($this->line(...), $summary->header());

        $this->table(
            ['Type', "Recall@{$run->k}"],
            array_map(
                fn (string $type, array $result): array => [$type, $result['recall'] === null ? 'n/a' : number_format($result['recall'], 2)],
                array_keys($summary->perType),
                $summary->perType,
            ),
        );
    }
}
