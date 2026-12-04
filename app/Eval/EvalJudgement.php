<?php

namespace App\Eval;

/**
 * The manual verdict on one eval answer.
 */
enum EvalJudgement: string
{
    case Correct = 'correct';
    case PartiallyCorrect = 'partially_correct';
    case Wrong = 'wrong';
}
