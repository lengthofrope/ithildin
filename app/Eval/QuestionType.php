<?php

namespace App\Eval;

/**
 * The eight question types of the eval set, taken from the briefing's example questions.
 */
enum QuestionType: string
{
    case SharedTaste = 'shared_taste';
    case Path = 'path';
    case EnrichedLink = 'enriched_link';
    case Temporal = 'temporal';
    case Collection = 'collection';
    case FuzzyRecall = 'fuzzy_recall';
    case GiftIdeas = 'gift_ideas';
    case Discovery = 'discovery';
}
