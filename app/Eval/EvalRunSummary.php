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
