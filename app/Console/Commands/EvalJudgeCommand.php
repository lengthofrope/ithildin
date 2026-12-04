<?php

namespace App\Console\Commands;

use App\Eval\EvalJudgement;
use App\Eval\EvalQuestions;
use App\Models\EvalAnswer;
use App\Models\EvalRun;
use Illuminate\Console\Command;

/**
 * Records a manual judgement for every answer of an eval run that has none yet.
 */
class EvalJudgeCommand extends Command
{
    protected $signature = 'ithildin:eval-judge {run : The id of the eval run}';

    protected $description = 'Judge the unjudged answers of an eval run as correct, partially correct or wrong';

    /**
     * Show every unjudged answer next to its question and expected answer and store the chosen judgement; fails for an unknown run.
     */
    public function handle(EvalQuestions $questions): int
    {
        $run = EvalRun::findByArgument($this->argument('run'));
        if ($run === null) {
            $this->error("Eval run {$this->argument('run')} does not exist.");

            return self::FAILURE;
        }

        $unjudged = $run->answers()->whereNull('judgement')->orderBy('question_id')->get();
        foreach ($unjudged as $answer) {
            $this->show($answer, $questions->find($answer->question_id));

            $choice = $this->choice('Judgement', array_column(EvalJudgement::cases(), 'value'));
            $answer->update(['judgement' => EvalJudgement::from($choice)]);
        }

        $this->info("Judged {$unjudged->count()} answers of run {$run->id}.");

        return self::SUCCESS;
    }

    /**
     * Print the question, the expected answer and the stored answer or its error.
     *
     * @param  array{question: string, expected_answer: string}|null  $question  null when the question is no longer in the file
     */
    private function show(EvalAnswer $answer, ?array $question): void
    {
        $this->newLine();
        $this->line("{$answer->question_id} ({$answer->question_type})");
        $this->line('Question: '.($question['question'] ?? '(no longer in the questions file)'));
        $this->line('Expected: '.($question['expected_answer'] ?? '(unknown)'));
        $this->line($answer->answer === null ? "Could not answer: {$answer->error}" : "Answer: {$answer->answer}");
        $this->line('Cited: '.($answer->cited_note_ids === [] ? 'none' : implode(', ', $answer->cited_note_ids)));
    }
}
