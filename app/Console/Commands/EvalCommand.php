<?php

namespace App\Console\Commands;

use App\Eval\EvalRunner;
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
     * Run the eval as the first global admin.
     */
    public function handle(EvalRunner $runner): int
    {
        $owner = User::query()->where('is_global_admin', true)->orderBy('id')->first();

        $runner->run($owner, (bool) $this->option('baseline'));

        return self::SUCCESS;
    }
}
