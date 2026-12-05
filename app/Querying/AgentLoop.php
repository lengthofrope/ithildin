<?php

namespace App\Querying;

use App\ModelProviders\ChatClient;
use App\ModelProviders\ChatMessage;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\Exceptions\ModelResponseInvalid;
use App\ModelProviders\ToolCall;
use App\ModelProviders\ToolChatReply;
use App\ModelProviders\ToolDefinition;

/**
 * The own agent loop (ADR-023): sends the question with the offered tools, runs every tool call the model makes inside the caller's context and repeats until the model calls the terminal answer tool or a stop condition hands over to the fallback.
 */
class AgentLoop
{
    private const int MALFORMED_IN_A_ROW = 2;

    /**
     * @param AgentTools $tools the data tools offered to the caller
     * @param AgentPrompt $prompt the system prompt, answer tool and correction
     */
    public function __construct(private readonly AgentTools $tools, private readonly AgentPrompt $prompt)
    {
    }

    /**
     * Run the loop for the question and return the agent's answer, citing only items a tool call returned.
     *
     * @param list<array{question: string, answer: string}> $history earlier turns of the session, oldest first
     *
     * @throws AgentStopped when the model fails, keeps replying unusably or exceeds the step limit
     */
    public function run(ToolContext $context, ChatClient $client, string $question, array $history): QueryAnswer
    {
        $offered = [];

        foreach ($this->tools->for($context) as $tool) {
            $offered[$tool->name()] = $tool;
        }

        $definitions = [
            ...array_map(fn (AgentTool $tool): ToolDefinition => new ToolDefinition($tool->name(), $tool->description(), $tool->parameters()), array_values($offered)),
            $this->prompt->answerTool(),
        ];
        $messages = $this->messages($context, $question, $history);
        $ledger = new CitationLedger();
        $log = new ToolCallLog();
        $malformed = 0;

        for ($step = 0; $step < (int) config('ithildin.agent.max_steps'); $step++) {
            $reply = $this->reply($client, $messages, $definitions, $log);

            if ($reply === null || ! $reply->hasToolCalls()) {
                if ($reply !== null) {
                    if ($reply->content !== '') {
                        $messages[] = ChatMessage::assistant($reply->content);
                    }

                    $messages[] = ChatMessage::user(AgentPrompt::CORRECTION);
                }

                $malformed = $this->malformed($malformed, $log);

                continue;
            }

            $messages[] = ChatMessage::assistant($reply->content, $reply->toolCalls);
            $usable = false;

            foreach ($this->answerLast($reply->toolCalls) as $call) {
                if ($call->name === AgentPrompt::ANSWER_TOOL) {
                    $invalid = $this->invalidAnswer($call);

                    if ($invalid === null) {
                        return $this->answer($call, $ledger, $log);
                    }

                    $messages[] = ChatMessage::toolResult($call->id, $call->name, $invalid->payload);

                    continue;
                }

                [$result, $wellFormed] = $this->runTool($context, $offered, $call);
                $usable = $usable || $wellFormed;
                $ledger->record($result);
                $log->add($call->name, $call->arguments, $result);
                $messages[] = ChatMessage::toolResult($call->id, $call->name, $result->payload);
            }

            $malformed = $usable ? 0 : $this->malformed($malformed, $log);
        }

        throw new AgentStopped(FallbackReason::StepLimit, $log->entries());
    }

    /**
     * The system prompt, the last configured history turns as user and assistant messages, then the question.
     *
     * @param list<array{question: string, answer: string}> $history
     * @return list<ChatMessage>
     */
    private function messages(ToolContext $context, string $question, array $history): array
    {
        $messages = [ChatMessage::system($this->prompt->system($context->realm))];
        $turns = max(0, (int) config('ithildin.agent.history_turns'));

        foreach ($turns === 0 ? [] : array_slice($history, -$turns) as $turn) {
            $messages[] = ChatMessage::user($turn['question']);
            $messages[] = ChatMessage::assistant($turn['answer']);
        }

        $messages[] = ChatMessage::user($question);

        return $messages;
    }

    /**
     * The model's next reply, or null when the driver could not read its tool calls; any other failed call stops the loop.
     *
     * @param list<ChatMessage> $messages
     * @param list<ToolDefinition> $definitions
     *
     * @throws AgentStopped with reason model_failed
     */
    private function reply(ChatClient $client, array $messages, array $definitions, ToolCallLog $log): ?ToolChatReply
    {
        try {
            return $client->chatWithTools($messages, $definitions);
        } catch (ModelResponseInvalid) {
            return null;
        } catch (ModelCallFailed $failure) {
            throw new AgentStopped(FallbackReason::ModelFailed, $log->entries(), $failure);
        }
    }

    /**
     * The tool calls of a reply with the answer calls moved behind the data calls, so the answer can cite what those data calls return.
     *
     * @param list<ToolCall> $calls
     * @return list<ToolCall>
     */
    private function answerLast(array $calls): array
    {
        $isAnswer = fn (ToolCall $call): bool => $call->name === AgentPrompt::ANSWER_TOOL;

        return [
            ...array_values(array_filter($calls, fn (ToolCall $call): bool => ! $isAnswer($call))),
            ...array_values(array_filter($calls, $isAnswer)),
        ];
    }

    /**
     * Run one data tool call; an unknown tool or invalid arguments give an error result and mark the call as malformed.
     *
     * @param array<string, AgentTool> $offered the tools offered to the caller by name
     * @return array{0: ToolResult, 1: bool} the result and whether the call was well formed
     */
    private function runTool(ToolContext $context, array $offered, ToolCall $call): array
    {
        $tool = $offered[$call->name] ?? null;

        if ($tool === null) {
            return [ToolResult::error(sprintf('There is no tool "%s"; use one of: %s.', $call->name, implode(', ', [...array_keys($offered), AgentPrompt::ANSWER_TOOL]))), false];
        }

        $invalid = ToolArguments::validate($tool->parameters(), $call->arguments);

        if ($invalid !== null) {
            return [$invalid, false];
        }

        return [$tool->run($context, $call->arguments), true];
    }

    /**
     * Count one more malformed step in a row, stopping the loop at the second.
     *
     * @throws AgentStopped with reason malformed
     */
    private function malformed(int $inARow, ToolCallLog $log): int
    {
        if ($inARow + 1 >= self::MALFORMED_IN_A_ROW) {
            throw new AgentStopped(FallbackReason::Malformed, $log->entries());
        }

        return $inARow + 1;
    }

    /**
     * The error result for an answer call whose arguments do not fit the answer tool or whose answer is blank, else null.
     */
    private function invalidAnswer(ToolCall $call): ?ToolResult
    {
        $invalid = ToolArguments::validate($this->prompt->answerTool()->parameters, $call->arguments);

        if ($invalid === null && trim($call->arguments['answer']) === '') {
            return ToolResult::error('The argument "answer" must not be empty.');
        }

        return $invalid;
    }

    /**
     * The agent's answer from a valid answer tool call, citing only what the ledger holds.
     */
    private function answer(ToolCall $call, CitationLedger $ledger, ToolCallLog $log): QueryAnswer
    {
        return new QueryAnswer(
            trim($call->arguments['answer']),
            $ledger->cite($call->arguments['cited_node_ids'] ?? [], $call->arguments['cited_edge_ids'] ?? [], $call->arguments['cited_note_ids'] ?? []),
            QueryAnswer::MODE_AGENT,
            null,
            $log->entries(),
        );
    }
}
