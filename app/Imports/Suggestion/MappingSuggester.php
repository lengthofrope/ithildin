<?php

namespace App\Imports\Suggestion;

use App\Graph\UnknownOntologyType;
use App\Imports\InvalidImportMapping;
use App\ModelProviders\ChatClient;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\ImportBatch;
use Closure;
use JsonException;

/**
 * Asks the realm's extraction model for a mapping of an uploaded file: sample and candidates, a schema-constrained chat call, one retry with the validation errors, then the reply converted against the ontology. Never touches the batch, its rows or the graph.
 */
class MappingSuggester
{
    private const RETRY = "Your reply was invalid:\n%s\nReply again with only JSON that follows the schema.";

    private const NO_SUGGESTION = 'No suggestion could be made: %s';

    /**
     * @param ModelClientFactory $models the single entry point for model clients
     * @param SuggestionCandidates $candidates the graph nodes the uploader may see and the suggestion may reuse
     * @param MappingSuggestionPrompt $prompt builds the messages of the call
     * @param MappingSuggestionSchema $schema the reply schema and its validator
     * @param SuggestionToMapping $converter drops what is not allowed and builds the mapping
     */
    public function __construct(
        private readonly ModelClientFactory $models,
        private readonly SuggestionCandidates $candidates,
        private readonly MappingSuggestionPrompt $prompt,
        private readonly MappingSuggestionSchema $schema,
        private readonly SuggestionToMapping $converter,
    ) {
    }

    /**
     * The suggestion for the batch, or a failure with the reason when no model serves the realm, the call fails or the model replies invalidly twice.
     */
    public function suggest(ImportBatch $batch): MappingSuggestionResult
    {
        $sample = SuggestionSample::of($batch);

        try {
            $client = $this->models->chat(ModelRole::Extraction, $batch->realm);
        } catch (ModelNotConfigured|ModelCapabilityMissing $missing) {
            return MappingSuggestionResult::failed($missing->getMessage());
        }

        $candidates = $this->candidates->for($batch->uploader, $batch->realm, $sample);
        $convert = fn (array $reply): array => $this->converter->convert($batch, $reply, $sample->headers, $candidates['person']);

        try {
            return $this->respond($client, $this->prompt->messages($sample, $candidates), $convert);
        } catch (ModelCallFailed|ModelCapabilityMissing $failure) {
            return MappingSuggestionResult::failed($failure->getMessage());
        }
    }

    /**
     * Call the model and interpret its reply, retrying once with the errors.
     *
     * @param list<array{role: string, content: string}> $messages
     * @param Closure(array<string, mixed>): array<string, mixed> $convert
     *
     * @throws ModelCallFailed when the model cannot be reached, answers with an HTTP error or times out
     * @throws ModelCapabilityMissing when the model's driver cannot do structured chat
     */
    private function respond(ChatClient $client, array $messages, Closure $convert): MappingSuggestionResult
    {
        $raw = $client->chat($messages, $this->schema->schema());
        [$suggestion, $errors] = $this->interpret($raw, $convert);

        if ($errors === []) {
            return MappingSuggestionResult::suggested($suggestion);
        }

        $raw = $client->chat([
            ...$messages,
            ['role' => 'assistant', 'content' => $raw],
            ['role' => 'user', 'content' => sprintf(self::RETRY, implode("\n", $errors))],
        ], $this->schema->schema());
        [$suggestion, $errors] = $this->interpret($raw, $convert);

        return $errors === []
            ? MappingSuggestionResult::suggested($suggestion)
            : MappingSuggestionResult::failed(sprintf(self::NO_SUGGESTION, implode('; ', $errors)));
    }

    /**
     * Decode, validate and convert a reply; malformed or truncated JSON, schema violations and a mapping the validation refuses as a whole are errors.
     *
     * @param Closure(array<string, mixed>): array<string, mixed> $convert
     * @return array{0: array<string, mixed>|null, 1: list<string>}
     */
    private function interpret(string $raw, Closure $convert): array
    {
        try {
            $reply = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            return [null, ["$: not valid JSON ({$invalid->getMessage()})"]];
        }

        $errors = $this->schema->validate($reply);

        if ($errors !== []) {
            return [null, $errors];
        }

        try {
            return [$convert($reply), []];
        } catch (InvalidImportMapping|UnknownOntologyType $refused) {
            return [null, [$refused->getMessage()]];
        }
    }
}
