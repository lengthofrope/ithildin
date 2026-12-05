<?php

namespace App\Models;

use App\Eval\EvalJudgement;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The answer to one eval question in a run: what was retrieved and cited, its recall and the manual judgement.
 */
#[Fillable([
    'realm_id',
    'question_id',
    'question_type',
    'answer',
    'error',
    'retrieved_note_ids',
    'cited_note_ids',
    'recall',
    'judgement',
    'mode_used',
    'fallback_reason',
    'tool_calls',
])]
class EvalAnswer extends Model
{
    /**
     * The run the answer belongs to.
     *
     * @return BelongsTo<EvalRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(EvalRun::class, 'eval_run_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'retrieved_note_ids' => 'array',
            'cited_note_ids' => 'array',
            'recall' => 'float',
            'tool_calls' => 'array',
            'judgement' => EvalJudgement::class,
        ];
    }
}
