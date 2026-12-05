<?php

namespace App\Eval;

use App\Models\EvalAnswer;
use App\Models\EvalRun;
use App\Models\ProviderModel;

/**
 * The stored results of one eval run summed up per question type: recall@k and how many answers got each judgement.
 */
class EvalRunSummary
{
    private const array GRAPH_TOOLS = ['find_entity', 'get_neighbors', 'shortest_path', 'common_neighbors', 'run_cypher'];

    /**
     * @param  EvalRun  $run  the summarised run
     * @param  array<string, array{recall: ?float, judgements: array<string, int>}>  $perType  per type in order of first question id, judgement counts keyed by `EvalJudgement` value
     * @param  int  $unjudged  answers without a judgement
     */
    private function __construct(
        public readonly EvalRun $run,
        public readonly array $perType,
        public readonly int $unjudged,
    ) {}

    /**
     * Summarise the stored answers of a run.
     */
    public static function of(EvalRun $run): self
    {
        $answers = $run->answers()->orderBy('question_id')->get();
        $recall = (new RecallAtK($run->k))->averagePerType(
            $answers->map(fn (EvalAnswer $answer): array => ['type' => $answer->question_type, 'recall' => $answer->recall]),
        );

        $perType = [];
        foreach ($recall as $type => $average) {
            $perType[$type] = [
                'recall' => $average,
                'judgements' => array_fill_keys(array_column(EvalJudgement::cases(), 'value'), 0),
            ];
        }
        foreach ($answers as $answer) {
            if ($answer->judgement !== null) {
                $perType[$answer->question_type]['judgements'][$answer->judgement->value]++;
            }
        }

        return new self($run, $perType, $answers->whereNull('judgement')->count());
    }

    /**
     * How many answers of the type used a graph tool, search_notes and the fallback, as "graph / search / fallback"; "rag" for a run that was asked through RAG.
     */
    public function toolCounts(string $type): string
    {
        if ($this->run->mode === 'rag') {
            return 'rag';
        }

        $counts = ['graph' => 0, 'search' => 0, 'fallback' => 0];
        foreach ($this->run->answers->where('question_type', $type) as $answer) {
            $names = array_column($answer->tool_calls ?? [], 'name');
            $counts['graph'] += array_intersect($names, self::GRAPH_TOOLS) === [] ? 0 : 1;
            $counts['search'] += in_array('search_notes', $names, true) ? 1 : 0;
            $counts['fallback'] += $answer->mode_used === 'fallback' ? 1 : 0;
        }

        return implode(' / ', $counts);
    }

    /**
     * Per question, in question id order: the id, who answered (with the fallback reason) and the tools called, "-" for none.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public function questionTools(): array
    {
        return $this->run->answers->sortBy('question_id')->map(fn (EvalAnswer $answer): array => [
            $answer->question_id,
            $answer->mode_used === 'fallback' ? "fallback ({$answer->fallback_reason})" : $answer->mode_used,
            implode(', ', array_column($answer->tool_calls ?? [], 'name')) ?: '-',
        ])->values()->all();
    }

    /**
     * The lines that introduce the run: id and baseline flag, retrieval settings and both models.
     *
     * @return list<string>
     */
    public function header(): array
    {
        return [
            "Run {$this->run->id}".($this->run->is_baseline ? ' (baseline)' : ''),
            "k {$this->run->k}, min similarity {$this->run->min_similarity}",
            'Embeddings: '.$this->modelName($this->run->embeddingModel),
            'Query: '.$this->modelName($this->run->queryModel),
        ];
    }

    /**
     * The model as "provider / model".
     */
    private function modelName(ProviderModel $model): string
    {
        return "{$model->provider->name} / {$model->name}";
    }
}
