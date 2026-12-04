<?php

use App\Eval\EvalJudgement;
use App\Models\EvalRun;
use App\Models\ProviderModel;
use App\Models\Realm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
});

/**
 * Store a finished run in the test realm with the given answers.
 *
 * @param  list<array{0: string, 1: string, 2: ?float, 3: ?EvalJudgement}>  $answers  question id, type, recall, judgement
 * @param  array<string, mixed>  $attributes
 */
function reportRun(array $answers, array $attributes = []): EvalRun
{
    $run = EvalRun::create([
        'realm_id' => test()->realm->id,
        'embedding_model_id' => ProviderModel::query()->where('embeddings', true)->value('id'),
        'query_model_id' => ProviderModel::query()->where('embeddings', false)->value('id'),
        'k' => 5,
        'min_similarity' => 0.5,
        'started_at' => now(),
        'finished_at' => now(),
        ...$attributes,
    ]);

    foreach ($answers as [$questionId, $type, $recall, $judgement]) {
        $run->answers()->create([
            'realm_id' => $run->realm_id,
            'question_id' => $questionId,
            'question_type' => $type,
            'answer' => 'An answer.',
            'retrieved_note_ids' => [],
            'cited_note_ids' => [],
            'recall' => $recall,
            'judgement' => $judgement,
        ]);
    }

    return $run;
}

/**
 * Run eval-report and return its exit code and output.
 *
 * @param  array<string, mixed>  $arguments
 * @return array{0: int, 1: string}
 */
function evalReport(array $arguments): array
{
    $code = Artisan::call('ithildin:eval-report', $arguments);

    return [$code, Artisan::output()];
}

/**
 * A regular expression for one table row with the given cells, separated by pipes and padding.
 *
 * @param  list<string>  $cells
 */
function tableRow(array $cells): string
{
    return '/\|\s*'.implode('\s*\|\s*', array_map(fn (string $cell): string => preg_quote($cell, '/'), $cells)).'\s*\|/';
}

it('prints recall@k and the judgement counts per type of one run, with the unjudged count', function () {
    $run = reportRun([
        ['q01', 'temporal', 1.0, EvalJudgement::Correct],
        ['q02', 'temporal', 0.5, EvalJudgement::PartiallyCorrect],
        ['q03', 'temporal', 0.0, EvalJudgement::Correct],
        ['q04', 'discovery', null, EvalJudgement::Wrong],
        ['q05', 'discovery', null, null],
    ], ['is_baseline' => true]);

    [$code, $output] = evalReport(['run' => $run->id]);

    expect($code)->toBe(0)
        ->and($output)->toContain("Run {$run->id} (baseline)", 'k 5, min similarity 0.5', 'unjudged 1')
        ->and($output)->toMatch(tableRow(['Type', "#{$run->id} Recall@5", "#{$run->id} Correct / partial / wrong"]))
        ->and($output)->toMatch(tableRow(['temporal', '0.50', '2 / 1 / 0']))
        ->and($output)->toMatch(tableRow(['discovery', 'n/a', '0 / 0 / 1']));
});
