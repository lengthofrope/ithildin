<?php

namespace Tests\Support;

use App\ModelProviders\ChatDriver;
use App\ModelProviders\ChatMessage;
use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\EmbeddingsDriver;
use App\ModelProviders\ToolCall;
use App\ModelProviders\ToolChatDriver;
use App\ModelProviders\ToolChatReply;
use App\ModelProviders\ToolDefinition;
use App\Models\ModelProvider;
use App\Models\ProviderModel;
use LogicException;
use Throwable;

/**
 * Stands in for every model driver in the test suite: token-hash embeddings and scripted chat and tool-call replies, never a network call.
 */
class FakeModelDriver implements EmbeddingsDriver, ChatDriver, ToolChatDriver
{
    /** @var list<string|ToolChatReply|Throwable> */
    private array $replies = [];

    private ?Throwable $chatFailure = null;

    private ?Throwable $embeddingsFailure = null;

    private ?EmbeddingPurpose $failingPurpose = null;

    /** @var list<array{model: string, messages: list<array{role: string, content: string}>, format: array<string, mixed>|null}> */
    private array $chatRequests = [];

    /** @var list<array{model: string, inputs: list<string>, purpose: EmbeddingPurpose}> */
    private array $embedRequests = [];

    /** @var list<array{model: string, messages: list<ChatMessage>, tools: list<ToolDefinition>}> */
    private array $toolChatRequests = [];

    /**
     * Queue chat replies, returned one per chat call in order; a queued exception is thrown by its call instead.
     */
    public function replyWith(string|Throwable ...$replies): self
    {
        array_push($this->replies, ...$replies);

        return $this;
    }

    /**
     * Queue a tool-chat reply that asks for the tool calls; it shares the queue with replyWith(), whose strings answer tool chat as plain content.
     */
    public function replyWithToolCalls(ToolCall ...$calls): self
    {
        $this->replies[] = new ToolChatReply('', array_values($calls));

        return $this;
    }

    /**
     * Make every following chat and tool-chat call throw the exception.
     */
    public function failWith(Throwable $failure): self
    {
        $this->chatFailure = $failure;

        return $this;
    }

    /**
     * Make every following embedding call throw the exception, only those for the given purpose when one is given; null makes them succeed again.
     */
    public function failEmbeddingsWith(?Throwable $failure, ?EmbeddingPurpose $purpose = null): self
    {
        $this->embeddingsFailure = $failure;
        $this->failingPurpose = $purpose;

        return $this;
    }

    /**
     * The chat requests received so far, oldest first.
     *
     * @return list<array{model: string, messages: list<array{role: string, content: string}>, format: array<string, mixed>|null}>
     */
    public function chatRequests(): array
    {
        return $this->chatRequests;
    }

    /**
     * The tool-chat requests received so far, oldest first.
     *
     * @return list<array{model: string, messages: list<ChatMessage>, tools: list<ToolDefinition>}>
     */
    public function toolChatRequests(): array
    {
        return $this->toolChatRequests;
    }

    /**
     * The embedding requests received so far, oldest first.
     *
     * @return list<array{model: string, inputs: list<string>, purpose: EmbeddingPurpose}>
     */
    public function embedRequests(): array
    {
        return $this->embedRequests;
    }

    /**
     * Pass every connection check.
     */
    public function check(ModelProvider $provider): void
    {
    }

    /**
     * Return a normalised bag-of-words vector per input, hashing each lowercased word into one of the model's dimensions.
     *
     * @param  list<string>  $inputs
     * @return list<list<float>>
     */
    public function embed(ProviderModel $model, array $inputs, EmbeddingPurpose $purpose): array
    {
        $this->embedRequests[] = ['model' => $model->name, 'inputs' => $inputs, 'purpose' => $purpose];

        if ($this->embeddingsFailure !== null && ($this->failingPurpose === null || $this->failingPurpose === $purpose)) {
            throw $this->embeddingsFailure;
        }

        return array_map(fn (string $input) => $this->vector($input, (int) $model->dimensions), $inputs);
    }

    /**
     * Return the next scripted reply, or throw the scripted failure or queued exception.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @param  array<string, mixed>|null  $format
     */
    public function chat(ProviderModel $model, array $messages, ?array $format = null): string
    {
        $this->chatRequests[] = ['model' => $model->name, 'messages' => $messages, 'format' => $format];

        $reply = $this->nextReply();

        if ($reply instanceof ToolChatReply) {
            throw new LogicException('The fake model driver received a chat request while a tool-call reply was scripted next.');
        }

        return $reply;
    }

    /**
     * Return the next scripted reply as a tool-chat reply, a queued string as plain content, or throw the scripted failure or queued exception.
     *
     * @param  list<ChatMessage>  $messages
     * @param  list<ToolDefinition>  $tools
     */
    public function chatWithTools(ProviderModel $model, array $messages, array $tools): ToolChatReply
    {
        $this->toolChatRequests[] = ['model' => $model->name, 'messages' => $messages, 'tools' => $tools];

        $reply = $this->nextReply();

        return $reply instanceof ToolChatReply ? $reply : new ToolChatReply($reply);
    }

    /**
     * Take the next scripted reply, throwing the scripted failure, a queued exception, or a LogicException when nothing is queued.
     */
    private function nextReply(): string|ToolChatReply
    {
        if ($this->chatFailure !== null) {
            throw $this->chatFailure;
        }

        if ($this->replies === []) {
            throw new LogicException('The fake model driver received a chat request without a scripted reply.');
        }

        $reply = array_shift($this->replies);

        if ($reply instanceof Throwable) {
            throw $reply;
        }

        return $reply;
    }

    /**
     * Hash the words of the text into a unit vector of the given dimension.
     *
     * @return list<float>
     */
    private function vector(string $text, int $dimensions): array
    {
        $vector = array_fill(0, $dimensions, 0.0);

        foreach (preg_split('/\W+/u', mb_strtolower($text), flags: PREG_SPLIT_NO_EMPTY) as $word) {
            $vector[crc32($word) % $dimensions] += 1.0;
        }

        $length = sqrt(array_sum(array_map(fn (float $value) => $value * $value, $vector)));

        return $length > 0 ? array_map(fn (float $value) => $value / $length, $vector) : $vector;
    }
}
