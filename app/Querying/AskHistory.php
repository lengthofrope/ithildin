<?php

namespace App\Querying;

use App\Models\Realm;
use Illuminate\Contracts\Session\Session;

/**
 * The last turns of the Ask screen per realm, kept in the session: question, answer text, citations, mode, fallback reason and tool log.
 */
class AskHistory
{
    private const string KEY = 'ask.history.';

    /**
     * @param Session $session the session of the signed-in user
     */
    public function __construct(private readonly Session $session)
    {
    }

    /**
     * Add a turn and drop the oldest ones beyond `ithildin.agent.history_turns` (at least the newest turn is kept).
     */
    public function record(Realm $realm, string $question, QueryAnswer $answer): void
    {
        $turns = [...$this->turns($realm), [
            'question' => $question,
            'answer' => $answer->text,
            'citations' => array_map(fn (Citation $citation): array => [
                'kind' => $citation->kind,
                'id' => $citation->id,
                'label' => $citation->label,
                'origin' => $citation->origin,
                'type' => $citation->type,
                'source' => $citation->source,
            ], $answer->citations),
            'mode' => $answer->mode,
            'fallback_reason' => $answer->fallbackReason?->value,
            'tool_log' => $answer->toolLog,
        ]];

        $this->session->put(self::KEY.$realm->id, array_slice($turns, -max(1, (int) config('ithildin.agent.history_turns'))));
    }

    /**
     * The turns of the realm, oldest first.
     *
     * @return list<array{question: string, answer: string, citations: list<array{kind: string, id: string, label: string, origin: string, type: string|null, source?: string|null}>, mode: string, fallback_reason: string|null, tool_log: list<array<string, mixed>>}>
     */
    public function turns(Realm $realm): array
    {
        return $this->session->get(self::KEY.$realm->id, []);
    }

    /**
     * The turns as the plain pairs the agent takes as context.
     *
     * @return list<array{question: string, answer: string}>
     */
    public function forAgent(Realm $realm): array
    {
        return array_map(fn (array $turn): array => ['question' => $turn['question'], 'answer' => $turn['answer']], $this->turns($realm));
    }

    /**
     * Empty the history of the realm.
     */
    public function clear(Realm $realm): void
    {
        $this->session->forget(self::KEY.$realm->id);
    }
}
