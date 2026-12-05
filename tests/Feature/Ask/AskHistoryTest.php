<?php

use App\Models\Realm;
use App\Querying\AskHistory;
use App\Querying\Citation;
use App\Querying\FallbackReason;
use App\Querying\QueryAnswer;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * An agent answer with one cited note.
 */
function historyAnswer(string $text, ?FallbackReason $reason = null): QueryAnswer
{
    return new QueryAnswer(
        $text,
        [new Citation(Citation::KIND_NOTE, 'n1', 'A note', 'user')],
        $reason ? QueryAnswer::MODE_FALLBACK : QueryAnswer::MODE_AGENT,
        $reason,
        [['name' => 'search_notes', 'arguments' => ['query' => 'x'], 'nodes' => 0, 'edges' => 0, 'notes' => 1, 'error' => null]],
    );
}

beforeEach(function () {
    $this->history = new AskHistory(app('session.store'));
    $this->realm = Realm::factory()->create();
});

it('keeps the turns of a realm in order with their citations, mode, fallback reason and tool log', function () {
    $this->history->record($this->realm, 'Q1', historyAnswer('A1'));
    $this->history->record($this->realm, 'Q2', historyAnswer('A2', FallbackReason::StepLimit));

    $turns = $this->history->turns($this->realm);

    expect(array_column($turns, 'question'))->toBe(['Q1', 'Q2'])
        ->and($turns[1]['mode'])->toBe('fallback')
        ->and($turns[1]['fallback_reason'])->toBe('step_limit')
        ->and($turns[0]['citations'][0])->toBe(['kind' => 'note', 'id' => 'n1', 'label' => 'A note', 'origin' => 'user', 'type' => null, 'source' => null])
        ->and($turns[0]['tool_log'][0]['name'])->toBe('search_notes');
});

it('keeps only the last history_turns turns', function () {
    config()->set('ithildin.agent.history_turns', 2);
    foreach (['1', '2', '3'] as $n) {
        $this->history->record($this->realm, "Q$n", historyAnswer("A$n"));
    }

    expect(array_column($this->history->turns($this->realm), 'question'))->toBe(['Q2', 'Q3']);
});

it('shows another realm no turns and clears only the given realm', function () {
    $other = Realm::factory()->create();
    $this->history->record($this->realm, 'Q1', historyAnswer('A1'));
    $this->history->record($other, 'Q9', historyAnswer('A9'));

    expect($this->history->turns($other))->toHaveCount(1);

    $this->history->clear($this->realm);

    expect($this->history->turns($this->realm))->toBe([])
        ->and($this->history->turns($other))->toHaveCount(1);
});

it('hands the agent plain question and answer pairs', function () {
    $this->history->record($this->realm, 'Q1', historyAnswer('A1'));

    expect($this->history->forAgent($this->realm))->toBe([['question' => 'Q1', 'answer' => 'A1']]);
});
