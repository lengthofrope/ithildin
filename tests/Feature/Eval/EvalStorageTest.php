<?php

use App\Eval\EvalJudgement;
use App\Models\EvalRun;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Realms\RealmColumnAudit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

/**
 * Store one eval run in a fresh realm with the seeded models.
 *
 * @param  array<string, mixed>  $attributes
 */
function evalRun(array $attributes = []): EvalRun
{
    return EvalRun::create([
        'realm_id' => Realm::factory()->create()->id,
        'embedding_model_id' => ProviderModel::query()->where('embeddings', true)->value('id'),
        'query_model_id' => ProviderModel::query()->where('embeddings', false)->value('id'),
        'k' => 5,
        'min_similarity' => 0.5,
        'started_at' => now(),
        ...$attributes,
    ]);
}

it('creates realm-scoped eval tables', function () {
    expect(Schema::hasTable('eval_runs'))->toBeTrue()
        ->and(Schema::hasTable('eval_answers'))->toBeTrue()
        ->and(config('ithildin.global_tables'))->not->toContain('eval_runs', 'eval_answers')
        ->and(app(RealmColumnAudit::class)->violations())->toBe([]);
});

it('stores a run with its settings and answers', function () {
    $run = evalRun(['is_baseline' => true]);

    $run->answers()->create([
        'realm_id' => $run->realm_id,
        'question_id' => 'q01',
        'question_type' => 'lookup',
        'answer' => 'Blue.',
        'retrieved_note_ids' => ['a', 'b'],
        'cited_note_ids' => ['a'],
        'recall' => 0.5,
    ]);

    $stored = EvalRun::query()->with('answers')->findOrFail($run->id);
    $answer = $stored->answers->sole();

    expect($stored->is_baseline)->toBeTrue()
        ->and($stored->k)->toBe(5)
        ->and($stored->min_similarity)->toBe(0.5)
        ->and($stored->embeddingModel->embeddings)->toBeTrue()
        ->and($stored->queryModel->embeddings)->toBeFalse()
        ->and($answer->retrieved_note_ids)->toBe(['a', 'b'])
        ->and($answer->cited_note_ids)->toBe(['a'])
        ->and($answer->recall)->toBe(0.5)
        ->and($answer->judgement)->toBeNull()
        ->and($answer->run->is($stored))->toBeTrue();
});

it('is not a baseline unless marked', function () {
    expect(evalRun()->fresh()->is_baseline)->toBeFalse();
});

it('keeps recall null for a question without expected notes', function () {
    $run = evalRun();
    $answer = $run->answers()->create([
        'realm_id' => $run->realm_id,
        'question_id' => 'q30',
        'question_type' => 'discovery',
        'answer' => 'Nothing stands out.',
        'retrieved_note_ids' => [],
        'cited_note_ids' => [],
        'recall' => null,
    ]);

    expect($answer->fresh()->recall)->toBeNull();
});

it('stores the judgement of an answer', function () {
    $run = evalRun();
    $answer = $run->answers()->create([
        'realm_id' => $run->realm_id,
        'question_id' => 'q02',
        'question_type' => 'lookup',
        'answer' => null,
        'error' => 'Could not answer',
        'retrieved_note_ids' => [],
        'cited_note_ids' => [],
        'recall' => 0.0,
    ]);

    $answer->update(['judgement' => EvalJudgement::PartiallyCorrect]);

    expect($answer->fresh()->judgement)->toBe(EvalJudgement::PartiallyCorrect)
        ->and($answer->fresh()->error)->toBe('Could not answer')
        ->and($answer->fresh()->recall)->toBe(0.0);
});

it('refuses a second answer to the same question in one run', function () {
    $run = evalRun();
    $attributes = [
        'realm_id' => $run->realm_id,
        'question_id' => 'q01',
        'question_type' => 'lookup',
        'answer' => 'Blue.',
        'retrieved_note_ids' => [],
        'cited_note_ids' => [],
    ];

    $run->answers()->create($attributes);
    $run->answers()->create($attributes);
})->throws(UniqueConstraintViolationException::class);
