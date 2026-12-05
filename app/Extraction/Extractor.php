<?php

namespace App\Extraction;

use App\ModelProviders\ChatClient;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use App\Models\Note;
use App\Models\OntologyTypeProposal;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

/**
 * Runs one extraction of a note: candidates, prompt and schema-constrained chat call, one retry with the validation errors, then the parsed items stored for review. Never writes to the graph.
 */
class Extractor
{
    private const RETRY = "Your reply was invalid:\n%s\nReply again with only JSON that follows the schema.";

    /**
     * @param ModelClientFactory $models the single entry point for model clients
     * @param CandidateLookup $candidates finds the existing entities named in the note
     * @param ExtractionPrompt $prompt builds the messages of the call
     * @param ExtractionSchema $schema the response schema and its validator
     * @param ExtractionParser $parser turns a valid response into items
     */
    public function __construct(
        private readonly ModelClientFactory $models,
        private readonly CandidateLookup $candidates,
        private readonly ExtractionPrompt $prompt,
        private readonly ExtractionSchema $schema,
        private readonly ExtractionParser $parser,
    ) {
    }

    /**
     * Create a queued extraction of the note and dispatch the job that runs it once the surrounding transaction commits.
     *
     * @throws Throwable when the dispatch fails; the extraction is then marked failed with the reason, so it can be re-queued
     */
    public function queue(Note $note): Extraction
    {
        $extraction = Extraction::create(['note_id' => $note->id, 'realm_id' => $note->realm_id, 'status' => ExtractionStatus::Queued]);

        try {
            ExtractNote::dispatch($extraction->id);
        } catch (Throwable $failure) {
            $this->fail($extraction->refresh(), $failure->getMessage());

            throw $failure;
        }

        return $extraction;
    }

    /**
     * Extract the note into the given extraction, or into a new one; a withdrawn note supersedes it, a missing model or two invalid replies fail it.
     *
     * @throws ModelCallFailed when the model cannot be reached or times out, so the queue can retry; the extraction stays running without items
     */
    public function extract(Note $note, ?Extraction $extraction = null): Extraction
    {
        $extraction ??= Extraction::create(['note_id' => $note->id, 'realm_id' => $note->realm_id, 'status' => ExtractionStatus::Queued]);

        if ($note->withdrawn_at !== null) {
            return $this->finish($extraction, ExtractionStatus::Superseded);
        }

        $extraction->update(['status' => ExtractionStatus::Running, 'attempts' => $extraction->attempts + 1]);

        try {
            $client = $this->models->chat(ModelRole::Extraction, $note->realm);
        } catch (ModelNotConfigured|ModelCapabilityMissing $missing) {
            return $this->fail($extraction, $missing->getMessage());
        }

        $candidates = $this->candidates->lookup($note);
        $response = $this->respond($client, $this->prompt->messages($note, $candidates));

        if (is_string($response)) {
            return $this->fail($extraction, $response);
        }

        return $this->store($extraction, $this->parser->parse($response, $candidates), (string) $client->model()->id);
    }

    /**
     * Mark the extraction failed with the reason, for a job that gave up.
     */
    public function fail(Extraction $extraction, string $reason): Extraction
    {
        return $this->finish($extraction, ExtractionStatus::Failed, $reason);
    }

    /**
     * Call the model and validate its reply, retrying once with the errors; the valid response, or the failure reason as a string.
     *
     * @param list<array{role: string, content: string}> $messages
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, new_types: list<array<string, mixed>>}|string
     *
     * @throws ModelCallFailed
     */
    private function respond(ChatClient $client, array $messages): array|string
    {
        $raw = $client->chat($messages, $this->schema->schema());
        [$response, $errors] = $this->decode($raw);

        if ($errors === []) {
            return $response;
        }

        $raw = $client->chat([
            ...$messages,
            ['role' => 'assistant', 'content' => $raw],
            ['role' => 'user', 'content' => sprintf(self::RETRY, implode("\n", $errors))],
        ], $this->schema->schema());
        [$response, $errors] = $this->decode($raw);

        return $errors === [] ? $response : 'The extraction model gave an invalid response twice: '.implode('; ', $errors);
    }

    /**
     * Decode a reply and validate it against the schema; malformed and truncated JSON are validation errors too.
     *
     * @return array{0: mixed, 1: list<string>}
     */
    private function decode(string $raw): array
    {
        try {
            $response = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            return [null, ["$: not valid JSON ({$invalid->getMessage()})"]];
        }

        return [$response, $this->schema->validate($response)];
    }

    /**
     * Store the items, the proposed new types and the report in one transaction; an extraction without items is reviewed at once.
     */
    private function store(Extraction $extraction, ParsedExtraction $parsed, string $model): Extraction
    {
        return DB::transaction(function () use ($extraction, $parsed, $model): Extraction {
            $hash = $this->hash($parsed);
            $previous = $this->lastReviewed($extraction);
            $unchanged = $previous !== null && $previous->output_hash === $hash;
            $this->proposeTypes($extraction, $parsed, $unchanged);
            $decided = $unchanged ? $previous->items()->get()->keyBy(fn (ExtractionItem $item): string => $item->kind.'|'.$item->key) : collect();

            foreach ($parsed->items as $item) {
                $extraction->items()->create([
                    ...$item,
                    ...$this->decision($decided->get($item['kind'].'|'.$item['key'])),
                    'realm_id' => $extraction->realm_id,
                ]);
            }

            $extraction->update([
                'status' => $parsed->items === [] || $unchanged ? ExtractionStatus::Reviewed : ExtractionStatus::Proposed,
                'error' => null,
                'report' => ['dropped' => $parsed->dropped],
                'output_hash' => $hash,
                'model' => $model,
            ]);

            return $extraction;
        });
    }

    /**
     * Create a proposed type for each new type of the output, unless the output is carried over from a reviewed extraction that settled them already.
     */
    private function proposeTypes(Extraction $extraction, ParsedExtraction $parsed, bool $carriedOver): void
    {
        if ($carriedOver) {
            return;
        }

        foreach ($parsed->newTypes as $newType) {
            OntologyTypeProposal::query()->createOrFirst(
                ['kind' => $newType['kind'], 'name' => $newType['name'], 'status' => OntologyTypeProposalStatus::Proposed],
                ['realm_id' => $extraction->realm_id, 'description' => $newType['description'], 'extraction_id' => $extraction->id],
            );
        }
    }

    /**
     * The newest reviewed extraction of the same note before this one.
     */
    private function lastReviewed(Extraction $extraction): ?Extraction
    {
        return Extraction::query()
            ->where('note_id', $extraction->note_id)
            ->where('status', ExtractionStatus::Reviewed->value)
            ->whereNotNull('output_hash')
            ->where('id', '<', $extraction->id)
            ->latest('id')
            ->first();
    }

    /**
     * The reviewer's decision on the matching item of the last reviewed extraction, to carry over to an unchanged output; nothing when there is none.
     *
     * @return array<string, mixed>
     */
    private function decision(?ExtractionItem $decided): array
    {
        if ($decided === null) {
            return [];
        }

        return [
            'status' => $decided->status,
            'edited' => $decided->edited,
            'linked_node_id' => $decided->linked_node_id,
            'duplicate_of_existing' => $decided->duplicate_of_existing,
            'decided_by' => $decided->decided_by,
            'decided_at' => $decided->decided_at,
        ];
    }

    /**
     * The sha256 of the items and new types, independent of the order the model listed them in; an item without options hashes as it did before options existed.
     */
    private function hash(ParsedExtraction $parsed): string
    {
        $items = array_map(
            fn (array $item): array => array_filter([...$item, 'status' => $item['status']->value], fn (mixed $value, string $key): bool => $key !== 'options' || $value !== null, ARRAY_FILTER_USE_BOTH),
            $parsed->items,
        );
        usort($items, fn (array $a, array $b): int => [$a['kind'], $a['key']] <=> [$b['kind'], $b['key']]);
        $newTypes = $parsed->newTypes;
        usort($newTypes, fn (array $a, array $b): int => [$a['kind'], $a['name']] <=> [$b['kind'], $b['name']]);

        return hash('sha256', json_encode($this->sorted(['items' => $items, 'new_types' => $newTypes]), JSON_THROW_ON_ERROR));
    }

    /**
     * The value with every object's keys sorted, recursively.
     */
    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->sorted(...), $value);
    }

    /**
     * Close the extraction with the status and, for a failure, the reason.
     */
    private function finish(Extraction $extraction, ExtractionStatus $status, ?string $error = null): Extraction
    {
        $extraction->update(['status' => $status, 'error' => $error]);

        return $extraction;
    }
}
