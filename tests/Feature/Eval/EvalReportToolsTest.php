<?php

use App\Models\EvalRun;
use App\Models\ProviderModel;
use App\Models\Realm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

/**
 * Store a finished run with answers given as [question id, type, mode used, fallback reason, tool names].
 *
 * @param  list<array{0: string, 1: string, 2: string, 3: ?string, 4: ?list<string>}>  $answers
 * @param  array<string, mixed>  $attributes
 */
function toolsRun(array $answers, array $attributes = []): EvalRun
{
    $run = EvalRun::create([
        'realm_id' => Realm::factory()->create()->id,
        'embedding_model_id' => ProviderModel::query()->where('embeddings', true)->value('id'),
        'query_model_id' => ProviderModel::query()->where('embeddings', false)->value('id'),
        'k' => 5,
        'min_similarity' => 0.5,
        'started_at' => now(),
        'finished_at' => now(),
        ...$attributes,
    ]);

    foreach ($answers as [$id, $type, $modeUsed, $reason, $tools]) {
        $run->answers()->create([
            'realm_id' => $run->realm_id,
            'question_id' => $id,
            'question_type' => $type,
            'answer' => 'An answer.',
            'retrieved_note_ids' => [],
            'cited_note_ids' => [],
            'mode_used' => $modeUsed,
            'fallback_reason' => $reason,
            'tool_calls' => $tools === null ? null : array_map(fn (string $name): array => ['name' => $name, 'arguments' => [], 'nodes' => 0, 'edges' => 0, 'notes' => 0, 'note_ids' => [], 'error' => null], $tools),
        ]);
    }

    return $run;
}

/**
 * A regular expression for one table row with the given cells.
 *
 * @param  list<string>  $cells
 */
function toolsRow(array $cells): string
{
    return '/\|\s*'.implode('\s*\|\s*', array_map(fn (string $cell): string => preg_quote($cell, '/'), $cells)).'\s*\|/';
}

it('prints the tools used per question and the graph, search and fallback counts per type', function () {
    $run = toolsRun([
        ['q01', 'shared_taste', 'agent', null, ['find_entity', 'common_neighbors', 'search_notes']],
        ['q02', 'shared_taste', 'agent', null, ['search_notes']],
        ['q03', 'shared_taste', 'fallback', 'step_limit', ['find_entity', 'search_notes']],
        ['q04', 'path', 'agent', null, []],
    ], ['mode' => 'agent']);

    Artisan::call('ithildin:eval-report', ['run' => $run->id]);
    $output = Artisan::output();

    expect($output)->toMatch(toolsRow(['q01', 'agent', 'find_entity, common_neighbors, search_notes']))
        ->and($output)->toMatch(toolsRow(['q03', 'fallback (step_limit)', 'find_entity, search_notes']))
        ->and($output)->toMatch(toolsRow(['q04', 'agent', '-']))
        ->and($output)->toMatch(toolsRow(['Type', "#{$run->id} Graph / search / fallback"]))
        ->and($output)->toMatch(toolsRow(['shared_taste', '2 / 3 / 1']))
        ->and($output)->toMatch(toolsRow(['path', '0 / 0 / 0']));
});

it('shows rag in the tool columns of a RAG run next to the agent run it is compared with', function () {
    $baseline = toolsRun([['q01', 'path', 'rag', null, null]], ['is_baseline' => true, 'mode' => 'rag']);
    $run = toolsRun([['q01', 'path', 'agent', null, ['find_entity']]], ['realm_id' => $baseline->realm_id, 'mode' => 'agent']);

    Artisan::call('ithildin:eval-report', ['run' => $run->id]);
    $output = Artisan::output();

    expect($output)->toMatch(toolsRow(['Type', "#{$run->id} Graph / search / fallback", "#{$baseline->id} Graph / search / fallback"]))
        ->and($output)->toMatch(toolsRow(['path', '1 / 0 / 0', 'rag']))
        ->and($output)->toMatch(toolsRow(['q01', 'rag', '-']));
});
