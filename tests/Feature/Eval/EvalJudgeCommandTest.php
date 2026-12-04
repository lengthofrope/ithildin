<?php

use App\Eval\EvalJudgement;
use App\Models\EvalAnswer;
use App\Models\EvalRun;
use App\Models\ProviderModel;
use App\Models\Realm;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Store a run with one answer per given question id, judged where a judgement is given.
 *
 * @param  array<string, ?EvalJudgement>  $judgements  question id => judgement
 */
function runToJudge(array $judgements): EvalRun
{
    $run = EvalRun::create([
        'realm_id' => Realm::factory()->create()->id,
        'embedding_model_id' => ProviderModel::query()->where('embeddings', true)->value('id'),
        'query_model_id' => ProviderModel::query()->where('embeddings', false)->value('id'),
        'k' => 5,
        'min_similarity' => 0.5,
        'started_at' => now(),
        'finished_at' => now(),
    ]);

    foreach ($judgements as $questionId => $judgement) {
        $run->answers()->create([
            'realm_id' => $run->realm_id,
            'question_id' => $questionId,
            'question_type' => 'temporal',
            'answer' => "Answer to {$questionId}.",
            'retrieved_note_ids' => [],
            'cited_note_ids' => [],
            'recall' => null,
            'judgement' => $judgement,
        ]);
    }

    return $run;
}

/**
 * The eval question with the given id.
 *
 * @return array<string, mixed>
 */
function evalQuestion(string $id): array
{
    $questions = json_decode(file_get_contents(base_path('evals/questions.json')), true, flags: JSON_THROW_ON_ERROR);

    return collect($questions)->firstWhere('id', $id);
}

it('asks a judgement for every unjudged answer, showing the question, the expected answer and the answer, and stores it', function () {
    $run = runToJudge(['q01' => null, 'q02' => null]);

    $this->artisan('ithildin:eval-judge', ['run' => $run->id])
        ->expectsOutputToContain(evalQuestion('q01')['question'])
        ->expectsOutputToContain(evalQuestion('q01')['expected_answer'])
        ->expectsOutputToContain('Answer to q01.')
        ->expectsChoice('Judgement', 'correct', ['correct', 'partially_correct', 'wrong'])
        ->expectsOutputToContain(evalQuestion('q02')['question'])
        ->expectsChoice('Judgement', 'partially_correct', ['correct', 'partially_correct', 'wrong'])
        ->assertSuccessful();

    expect(EvalAnswer::where('question_id', 'q01')->sole()->judgement)->toBe(EvalJudgement::Correct)
        ->and(EvalAnswer::where('question_id', 'q02')->sole()->judgement)->toBe(EvalJudgement::PartiallyCorrect);
});

it('skips answers that already have a judgement and keeps them', function () {
    $run = runToJudge(['q01' => EvalJudgement::Wrong, 'q02' => null]);

    $this->artisan('ithildin:eval-judge', ['run' => $run->id])
        ->doesntExpectOutputToContain('Answer to q01.')
        ->expectsOutputToContain('Answer to q02.')
        ->expectsChoice('Judgement', 'correct', ['correct', 'partially_correct', 'wrong'])
        ->assertSuccessful();

    expect(EvalAnswer::where('question_id', 'q01')->sole()->judgement)->toBe(EvalJudgement::Wrong)
        ->and(EvalAnswer::where('question_id', 'q02')->sole()->judgement)->toBe(EvalJudgement::Correct);
});

it('shows the error of an answer the query model could not give', function () {
    $run = runToJudge(['q01' => null]);
    $run->answers()->sole()->update(['answer' => null, 'error' => 'Query model timed out.']);

    $this->artisan('ithildin:eval-judge', ['run' => $run->id])
        ->expectsOutputToContain('Could not answer: Query model timed out.')
        ->expectsChoice('Judgement', 'wrong', ['correct', 'partially_correct', 'wrong'])
        ->assertSuccessful();

    expect($run->answers()->sole()->judgement)->toBe(EvalJudgement::Wrong);
});

it('fails for an unknown run without judging anything', function () {
    $run = runToJudge(['q01' => null]);

    $this->artisan('ithildin:eval-judge', ['run' => $run->id + 1])
        ->expectsOutputToContain('does not exist')
        ->assertFailed();

    expect($run->answers()->sole()->judgement)->toBeNull();
});

it('fails cleanly for a run id that is not a number', function () {
    $this->artisan('ithildin:eval-judge', ['run' => 'latest'])
        ->expectsOutputToContain('Eval run latest does not exist')
        ->assertFailed();
});
