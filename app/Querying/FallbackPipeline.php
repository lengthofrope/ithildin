<?php

namespace App\Querying;

use App\ModelProviders\ChatClient;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\ModelCapability;
use App\Querying\Tools\FindEntity;
use App\Querying\Tools\GetNeighbors;
use App\Querying\Tools\SearchNotes;
use App\Retrieval\ContextBudget;
use App\Retrieval\CouldNotAnswer;

/**
 * The fixed pipeline that answers when the agent loop cannot (ADR-023): search_notes on the question, find_entity on its words,
 * get_neighbors for the top three entities, then one chat call over what fits the model's context; citations go through the ledger.
 */
class FallbackPipeline
{
    public const string NOTHING_FOUND = 'No matching notes or entities found.';

    public const int TOP_ENTITIES = 3;

    public const int MAX_WORDS = 8;

    private const int MIN_WORD_LENGTH = 3;

    private const string SYSTEM = <<<'PROMPT'
        You answer questions using only the notes and facts below. Each line starts with the kind and id of the item in square brackets; facts name the ids of their entities in parentheses.
        If they do not contain the answer, say so. Do not use any other knowledge.
        Reply with JSON: "answer" holds the answer, "cited_node_ids", "cited_edge_ids" and "cited_note_ids" the ids of the entities, facts and notes it is based on.

        %s
        PROMPT;

    private const array FORMAT = [
        'type' => 'object',
        'properties' => [
            'answer' => ['type' => 'string', 'minLength' => 1],
            'cited_node_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
            'cited_edge_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
            'cited_note_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'required' => ['answer', 'cited_node_ids', 'cited_edge_ids', 'cited_note_ids'],
    ];

    /**
     * @param SearchNotes $searchNotes hybrid note search
     * @param FindEntity $findEntity entity lookup by name or alias
     * @param GetNeighbors $getNeighbors neighbours of an entity
     */
    public function __construct(
        private readonly SearchNotes $searchNotes,
        private readonly FindEntity $findEntity,
        private readonly GetNeighbors $getNeighbors,
    ) {
    }

    /**
     * Answer the question without the agent loop; with nothing found it says so without a chat call.
     *
     * @param list<array{name: string, arguments: array<mixed>, nodes: int, edges: int, notes: int, error: string|null}> $toolLog the calls the agent made before it stopped
     *
     * @throws CouldNotAnswer when the chat call fails or its reply holds no answer
     */
    public function answer(ToolContext $context, ChatClient $client, string $question, FallbackReason $reason, array $toolLog = []): QueryAnswer
    {
        $log = new ToolCallLog($toolLog);
        $found = $this->gather($context, $question, $log);

        if ($found['nodes'] === [] && $found['edges'] === [] && $found['notes'] === []) {
            return new QueryAnswer(self::NOTHING_FOUND, [], QueryAnswer::MODE_FALLBACK, $reason, $log->entries());
        }

        ['context' => $text, 'sent' => $sent] = $this->fit($found, $this->budget($client, $question));
        $ledger = new CitationLedger();
        $ledger->record($sent);
        $reply = $this->ask($client, $question, $text);

        return new QueryAnswer(
            $reply['answer'],
            $ledger->cite($reply['cited_node_ids'], $reply['cited_edge_ids'], $reply['cited_note_ids']),
            QueryAnswer::MODE_FALLBACK,
            $reason,
            $log->entries(),
        );
    }

    /**
     * Run the fixed tool calls and collect their citable items by id, in the order they were found.
     *
     * @return array{nodes: array<string, array<string, mixed>>, edges: array<string, array<string, mixed>>, notes: array<string, array<string, mixed>>}
     */
    private function gather(ToolContext $context, string $question, ToolCallLog $log): array
    {
        $found = ['nodes' => [], 'edges' => [], 'notes' => []];
        $collect = function (AgentTool $tool, array $arguments) use ($context, $log, &$found): ToolResult {
            $result = $tool->run($context, $arguments);
            $log->add($tool->name(), $arguments, $result);

            foreach (['nodes' => $result->nodes, 'edges' => $result->edges, 'notes' => $result->notes] as $kind => $items) {
                foreach ($items as $item) {
                    $found[$kind][$item['id']] ??= $item;
                }
            }

            return $result;
        };

        $collect($this->searchNotes, ['query' => $question]);
        $matches = [];

        foreach ($this->words($question) as $word) {
            foreach ($collect($this->findEntity, ['name' => $word])->nodes as $node) {
                $matches[$node['id']] = ($matches[$node['id']] ?? 0) + 1;
            }
        }

        foreach ($this->topEntities($matches) as $id) {
            $collect($this->getNeighbors, ['id' => $id]);
        }

        return $found;
    }

    /**
     * The distinct lowercased words of the question long enough to look up, at most MAX_WORDS.
     *
     * @return list<string>
     */
    private function words(string $question): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($question), $matches);
        $words = array_filter($matches[0], fn (string $word): bool => mb_strlen($word) >= self::MIN_WORD_LENGTH);

        return array_slice(array_values(array_unique($words)), 0, self::MAX_WORDS);
    }

    /**
     * The ids of the entities most words matched, first found first on a tie, at most TOP_ENTITIES.
     *
     * @param array<string, int> $matches matched word count by entity id, in the order found
     * @return list<string>
     */
    private function topEntities(array $matches): array
    {
        $order = array_flip(array_map('strval', array_keys($matches)));
        $ids = array_keys($order);
        usort($ids, fn (string $a, string $b): int => [$matches[$b], $order[$a]] <=> [$matches[$a], $order[$b]]);

        return array_slice($ids, 0, self::TOP_ENTITIES);
    }

    /**
     * The characters the context may take: the model's context size (or the configured fallback) as a budget, minus the question.
     */
    private function budget(ChatClient $client, string $question): int
    {
        $tokens = $client->model()->context_size;
        $tokens = $tokens !== null && $tokens > 0 ? $tokens : (int) config('ithildin.retrieval.fallback_context_size');

        return ContextBudget::forContextSize($tokens)->withoutQuestion($question)->characters;
    }

    /**
     * The context lines that fit the budget, notes first, then facts, then entities no fact names, stopping at the first line that does not fit; the items on those lines are the only ones that can be cited.
     *
     * @param array{nodes: array<string, array<string, mixed>>, edges: array<string, array<string, mixed>>, notes: array<string, array<string, mixed>>} $found
     * @return array{context: string, sent: ToolResult}
     */
    private function fit(array $found, int $budget): array
    {
        $candidates = [];

        foreach ($found['notes'] as $note) {
            $candidates[] = [sprintf('[note %s] %s: %s', $note['id'], mb_substr($note['created_at'], 0, 10), $note['excerpt']), [], [], [$note]];
        }

        $named = [];

        foreach ($found['edges'] as $edge) {
            $from = $found['nodes'][$edge['from'] ?? ''] ?? null;
            $to = $found['nodes'][$edge['to'] ?? ''] ?? null;
            $ends = array_values(array_filter([$from, $to]));
            $line = $from !== null && $to !== null
                ? sprintf('[edge %s] %s (%s) %s %s (%s)', $edge['id'], $from['name'] ?? $from['label'], $from['id'], $edge['type'], $to['name'] ?? $to['label'], $to['id'])
                : sprintf('[edge %s] %s', $edge['id'], $edge['type']);
            $candidates[] = [$line, $ends, [$edge], []];
            $named += array_flip(array_column($ends, 'id'));
        }

        foreach ($found['nodes'] as $id => $node) {
            if (! isset($named[$id])) {
                $candidates[] = [sprintf('[node %s] %s: %s', $node['id'], $node['label'], $node['name'] ?? ''), [$node], [], []];
            }
        }

        $lines = [];
        $sent = ['nodes' => [], 'edges' => [], 'notes' => []];
        $remaining = $budget;

        foreach ($candidates as [$line, $nodes, $edges, $notes]) {
            $length = mb_strlen($line) + ($lines === [] ? 0 : 1);

            if ($length > $remaining) {
                break;
            }

            $lines[] = $line;
            $remaining -= $length;
            array_push($sent['nodes'], ...$nodes);
            array_push($sent['edges'], ...$edges);
            array_push($sent['notes'], ...$notes);
        }

        return ['context' => implode("\n", $lines), 'sent' => new ToolResult('', $sent['nodes'], $sent['edges'], $sent['notes'])];
    }

    /**
     * Ask the one chat call, with the JSON schema when the model has structured output, and read the reply leniently.
     *
     * @return array{answer: string, cited_node_ids: list<mixed>, cited_edge_ids: list<mixed>, cited_note_ids: list<mixed>}
     *
     * @throws CouldNotAnswer
     */
    private function ask(ChatClient $client, string $question, string $context): array
    {
        $format = $client->model()->hasCapability(ModelCapability::StructuredOutput) ? self::FORMAT : null;

        try {
            $raw = $client->chat([
                ['role' => 'system', 'content' => sprintf(self::SYSTEM, $context)],
                ['role' => 'user', 'content' => $question],
            ], $format);
        } catch (ModelCallFailed $failure) {
            throw CouldNotAnswer::callFailed($failure);
        }

        return $this->reply($raw);
    }

    /**
     * Read the reply: a JSON object, else the first JSON object inside the text, else the whole text as an answer without citations.
     *
     * @return array{answer: string, cited_node_ids: list<mixed>, cited_edge_ids: list<mixed>, cited_note_ids: list<mixed>}
     *
     * @throws CouldNotAnswer when the reply is blank or a JSON object without a non-blank answer
     */
    private function reply(string $raw): array
    {
        $decoded = json_decode(trim($raw), true);

        if (! is_array($decoded) && preg_match('/\{.*\}/s', $raw, $match) === 1) {
            $decoded = json_decode($match[0], true);
        }

        if (! is_array($decoded)) {
            $decoded = ['answer' => $raw];
        }

        $answer = is_string($decoded['answer'] ?? null) ? trim($decoded['answer']) : '';

        if ($answer === '') {
            throw CouldNotAnswer::malformedReply($raw, []);
        }

        $ids = fn (string $key): array => is_array($decoded[$key] ?? null) ? array_values($decoded[$key]) : [];

        return ['answer' => $answer, 'cited_node_ids' => $ids('cited_node_ids'), 'cited_edge_ids' => $ids('cited_edge_ids'), 'cited_note_ids' => $ids('cited_note_ids')];
    }
}
