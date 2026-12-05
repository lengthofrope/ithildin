<?php

namespace App\Eval;

use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\EvalRun;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\EmbeddingStatus;
use App\Notes\NoteEmbedder;
use App\Retrieval\CouldNotAnswer;
use App\Retrieval\NoteHit;
use App\Retrieval\RagAnswerer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Runs the eval set: loads the fixture notes and graph, embeds the notes, asks every question through the RAG answerer and stores the run with its answers.
 */
class EvalRunner
{
    /**
     * @param  EvalFixtureLoader  $fixtures  puts the fixture notes into the realm "Eval"
     * @param  NoteEmbedder  $embedder  embeds a single note
     * @param  RagAnswerer  $answerer  answers a question from the retrieved notes
     * @param  ModelClientFactory  $models  the single entry point for model clients
     * @param  EvalQuestions  $questions  the questions to ask
     */
    public function __construct(
        private readonly EvalFixtureLoader $fixtures,
        private readonly NoteEmbedder $embedder,
        private readonly RagAnswerer $answerer,
        private readonly ModelClientFactory $models,
        private readonly EvalQuestions $questions,
    ) {}

    /**
     * Run every question as the owner in the realm "Eval" and return the stored run; it becomes the realm's only baseline when asked to, or when the realm has no baseline yet and the run is clean. An unexpected failure while asking removes the unfinished run and is rethrown.
     *
     * @throws ModelNotConfigured when the realm "Eval" has no embeddings or query model, before anything is embedded
     * @throws ModelCapabilityMissing when a resolved model lacks its role's capability, before anything is embedded
     * @throws InvalidArgumentException when the fixture cannot be loaded into the realm "Eval"
     * @throws \JsonException when a graph fixture file is not valid JSON
     * @throws Throwable when a question fails with anything other than CouldNotAnswer
     */
    public function run(User $owner, bool $baseline = false): EvalRun
    {
        $realm = $this->fixtures->load($owner);
        $embeddingModelId = $this->models->embeddings($realm)->model()->id;
        $queryModelId = $this->models->chat(ModelRole::Query, $realm)->model()->id;
        $this->fixtures->loadGraph($owner, $realm);
        $this->embedMissing($realm, $embeddingModelId);

        $k = (int) config('ithildin.retrieval.top_k');
        $recall = new RecallAtK($k);
        $run = EvalRun::create([
            'realm_id' => $realm->id,
            'embedding_model_id' => $embeddingModelId,
            'query_model_id' => $queryModelId,
            'k' => $k,
            'min_similarity' => (float) config('ithildin.retrieval.min_similarity'),
            'started_at' => now(),
        ]);

        try {
            foreach ($this->questions->all() as $question) {
                $run->answers()->create([
                    'realm_id' => $realm->id,
                    'question_id' => $question['id'],
                    'question_type' => $question['type'],
                    ...$this->answer($owner, $realm, $question, $recall),
                ]);
            }
        } catch (Throwable $failure) {
            $run->delete();

            throw $failure;
        }

        DB::transaction(function () use ($run, $realm, $baseline): void {
            $makeBaseline = $baseline || ($this->isClean($run) && ! EvalRun::where('realm_id', $realm->id)->where('is_baseline', true)->exists());
            if ($makeBaseline) {
                EvalRun::where('realm_id', $realm->id)->where('is_baseline', true)->update(['is_baseline' => false]);
            }
            $run->update(['finished_at' => now(), 'is_baseline' => $makeBaseline]);
        });

        return $run;
    }

    /**
     * Ask one question and return the answer columns; a question the answerer cannot answer is stored with its error and the notes the query model was sent, none when the failure came before the query model was called.
     *
     * @param  array{question: string, expected_note_ids: list<string>}  $question
     * @return array<string, mixed>
     */
    private function answer(User $owner, Realm $realm, array $question, RecallAtK $recall): array
    {
        try {
            $answer = $this->answerer->ask($owner, $realm, $question['question']);
        } catch (CouldNotAnswer $failure) {
            $retrieved = $this->noteIds($failure->hits);

            return [
                'answer' => null,
                'error' => $failure->getMessage(),
                'retrieved_note_ids' => $retrieved,
                'cited_note_ids' => [],
                'recall' => $recall->forQuestion($question['expected_note_ids'], $retrieved),
            ];
        }

        $retrieved = $this->noteIds($answer->hits);

        return [
            'answer' => $answer->text,
            'error' => null,
            'retrieved_note_ids' => $retrieved,
            'cited_note_ids' => $answer->citedNoteIds,
            'recall' => $recall->forQuestion($question['expected_note_ids'], $retrieved),
        ];
    }

    /**
     * The note ids of the hits, in retrieval order.
     *
     * @param  list<NoteHit>  $hits
     * @return list<string>
     */
    private function noteIds(array $hits): array
    {
        return array_map(fn (NoteHit $hit): string => $hit->noteId, $hits);
    }

    /**
     * Whether every answer of the run succeeded and every fixture note is embedded with the run's embeddings model, so the run can serve as a baseline.
     */
    private function isClean(EvalRun $run): bool
    {
        return ! $run->answers()->whereNotNull('error')->exists() && $this->unembeddedCount($run) === 0;
    }

    /**
     * How many notes of the run's realm are not embedded with the run's embeddings model, so they could not be retrieved.
     */
    public function unembeddedCount(EvalRun $run): int
    {
        return $this->unembedded($run->realm_id, $run->embedding_model_id)->count();
    }

    /**
     * The realm's notes without an embedding from the given model.
     *
     * @return Builder<Note>
     */
    private function unembedded(int $realmId, int $modelId): Builder
    {
        return Note::query()
            ->where('realm_id', $realmId)
            ->whereDoesntHave('embedding', fn ($query) => $query->where('status', EmbeddingStatus::Embedded)->where('provider_model_id', $modelId));
    }

    /**
     * Embed the realm's notes that are not yet embedded with the given embeddings model; a failing note is marked failed and the rest continue.
     */
    private function embedMissing(Realm $realm, int $modelId): void
    {
        $notes = $this->unembedded($realm->id, $modelId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($notes as $note) {
            try {
                $this->embedder->embed($note);
            } catch (Throwable $failure) {
                $this->embedder->markFailed($note, $failure, 1);
            }
        }
    }
}
