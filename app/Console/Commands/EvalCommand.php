<?php

namespace App\Console\Commands;

use App\Eval\EvalRunner;
use App\Eval\RecallAtK;
use App\Models\EvalAnswer;
use App\Models\EvalRun;
use App\Models\ProviderModel;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Runs the eval set against the realm "Eval" and prints recall@k per question type.
 */
class EvalCommand extends Command
{
    protected $signature = 'ithildin:eval {--baseline : Make this run the baseline}';

    protected $description = 'Run the eval questions through RAG and store the run';

    /**
     * Run the eval as the first global admin and print the run's settings and recall@k per type; exits non-zero when there is no global admin or a question could not be answered.
     */
    public function handle(EvalRunner $runner): int
    {
        $owner = User::query()->where('is_global_admin', true)->orderBy('id')->first();
        if ($owner === null) {
            $this->error('The eval runs as a global admin; create one with ithildin:create-admin.');

            return self::FAILURE;
        }

        $run = $runner->run($owner, (bool) $this->option('baseline'));

        $this->print($run);

        $failed = $run->answers()->whereNotNull('error')->count();
        if ($failed > 0) {
            $this->error("{$failed} questions could not be answered; their errors are stored with the run.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Print the run's id, baseline flag, retrieval settings, models and recall@k per type.
     */
    private function print(EvalRun $run): void
    {
        $this->line("Run {$run->id}".($run->is_baseline ? ' (baseline)' : ''));
        $this->line("k {$run->k}, min similarity {$run->min_similarity}");
        $this->line('Embeddings: '.$this->modelName($run->embeddingModel));
        $this->line('Query: '.$this->modelName($run->queryModel));

        $perType = (new RecallAtK($run->k))->averagePerType(
            $run->answers()->orderBy('question_id')->get()->map(fn (EvalAnswer $answer): array => ['type' => $answer->question_type, 'recall' => $answer->recall]),
        );

        $this->table(
            ['Type', "Recall@{$run->k}"],
            array_map(fn (string $type, ?float $recall): array => [$type, $recall === null ? 'n/a' : number_format($recall, 2)], array_keys($perType), $perType),
        );
    }

    /**
     * The model as "provider / model".
     */
    private function modelName(ProviderModel $model): string
    {
        return "{$model->provider->name} / {$model->name}";
    }
}
