<?php

use App\Eval\EvalQuestions;
use App\Eval\EvalReport;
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
 * Store a finished run in the test realm with one recorded answer per given question.
 *
 * @param  list<array{id: string, type: string}>  $questions
 */
function coverageRun(array $questions): EvalRun
{
    $run = EvalRun::create([
        'realm_id' => test()->realm->id,
        'embedding_model_id' => ProviderModel::query()->where('embeddings', true)->value('id'),
        'query_model_id' => ProviderModel::query()->where('embeddings', false)->value('id'),
        'k' => 5,
        'min_similarity' => 0.5,
        'started_at' => now(),
        'finished_at' => now(),
    ]);

    foreach ($questions as $question) {
        $run->answers()->create([
            'realm_id' => $run->realm_id,
            'question_id' => $question['id'],
            'question_type' => $question['type'],
            'answer' => 'An answer.',
            'retrieved_note_ids' => [],
            'cited_note_ids' => [],
        ]);
    }

    return $run;
}

it('leaves no question type uncovered after a scripted run over all questions', function () {
    $questions = app(EvalQuestions::class)->all();
    $run = coverageRun($questions);

    $coverage = app(EvalReport::class)->typeCoverage($run);
    $types = array_values(array_unique(array_column($questions, 'type')));

    expect($questions)->toHaveCount(30)
        ->and($coverage['uncovered'])->toBe([])
        ->and(array_keys($coverage['counts']))->toEqualCanonicalizing($types)
        ->and(array_sum($coverage['counts']))->toBe(30);
});

it('counts the answers of every run of the realm and names the types without any', function () {
    $questions = app(EvalQuestions::class)->all();
    $subset = array_values(array_filter($questions, fn (array $question): bool => $question['type'] !== 'enriched_link'));
    $run = coverageRun($subset);
    coverageRun(array_slice($subset, 0, 1));

    $coverage = app(EvalReport::class)->typeCoverage($run);

    expect($coverage['uncovered'])->toBe(['enriched_link'])
        ->and($coverage['counts']['enriched_link'])->toBe(0)
        ->and(array_sum($coverage['counts']))->toBe(count($subset) + 1);
});

it('does not count the answers of another realm', function () {
    $questions = app(EvalQuestions::class)->all();
    $run = coverageRun(array_slice($questions, 0, 1));
    $this->realm = Realm::factory()->create();
    coverageRun($questions);

    expect(array_sum(app(EvalReport::class)->typeCoverage($run)['counts']))->toBe(1);
});

it('prints the type coverage in the eval report', function () {
    $questions = app(EvalQuestions::class)->all();
    $run = coverageRun(array_values(array_filter($questions, fn (array $question): bool => $question['type'] !== 'enriched_link')));

    Artisan::call('ithildin:eval-report', ['run' => $run->id]);
    $output = Artisan::output();

    expect($output)->toContain('Answers per question type, all runs')
        ->and($output)->toMatch('/\|\s*enriched_link\s*\|\s*0\s*\|/')
        ->and($output)->toContain('Types without a recorded answer: enriched_link');
});
