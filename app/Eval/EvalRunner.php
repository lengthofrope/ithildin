<?php

namespace App\Eval;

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
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs the eval set: loads and embeds the fixture notes, asks every question through the RAG answerer and stores the run with its answers.
 */
class EvalRunner
{
    public const QUESTIONS_PATH = 'evals/questions.json';

    /**
     * @param  EvalFixtureLoader  $fixtures  puts the fixture notes into the realm "Eval"
     * @param  NoteEmbedder  $embedder  embeds a single note
     * @param  RagAnswerer  $answerer  answers a question from the retrieved notes
     * @param  ModelClientFactory  $models  the single entry point for model clients
     */
    public function __construct(
        private readonly EvalFixtureLoader $fixtures,
        private readonly NoteEmbedder $embedder,
        private readonly RagAnswerer $answerer,
        private readonly ModelClientFactory $models,
    ) {}

    /**
     * Run every question as the owner in the realm "Eval" and return the stored run; it becomes the realm's only baseline when asked to or when the realm has no baseline yet.
     */
    public function run(User $owner, bool $baseline = false): EvalRun
    {
        $realm = $this->fixtures->load($owner);
        $this->embedMissing($realm);

        $k = (int) config('ithildin.retrieval.top_k');
        $recall = new RecallAtK($k);
        $run = EvalRun::create([
            'realm_id' => $realm->id,
            'embedding_model_id' => $this->models->embeddings($realm)->model()->id,
            'query_model_id' => $this->models->chat(ModelRole::Query, $realm)->model()->id,
            'k' => $k,
            'min_similarity' => (float) config('ithildin.retrieval.min_similarity'),
            'started_at' => now(),
        ]);

        foreach ($this->questions() as $question) {
            $run->answers()->create([
                'realm_id' => $realm->id,
                'question_id' => $question['id'],
                'question_type' => $question['type'],
                ...$this->answer($owner, $realm, $question, $recall),
            ]);
        }

        DB::transaction(function () use ($run, $realm, $baseline): void {
            $makeBaseline = $baseline || ! EvalRun::where('realm_id', $realm->id)->where('is_baseline', true)->exists();
            if ($makeBaseline) {
                EvalRun::where('realm_id', $realm->id)->where('is_baseline', true)->update(['is_baseline' => false]);
            }
            $run->update(['finished_at' => now(), 'is_baseline' => $makeBaseline]);
        });

        return $run;
    }

    /**
     * Ask one question and return the answer columns; a question the answerer cannot answer is stored with its error and nothing retrieved.
     *
     * @param  array{question: string, expected_note_ids: list<string>}  $question
     * @return array<string, mixed>
     */
    private function answer(User $owner, Realm $realm, array $question, RecallAtK $recall): array
    {
        try {
            $answer = $this->answerer->ask($owner, $realm, $question['question']);
        } catch (CouldNotAnswer $failure) {
            return [
                'answer' => null,
                'error' => $failure->getMessage(),
                'retrieved_note_ids' => [],
                'cited_note_ids' => [],
                'recall' => $recall->forQuestion($question['expected_note_ids'], []),
            ];
        }

        $retrieved = array_map(fn (NoteHit $hit): string => $hit->noteId, $answer->hits);

        return [
            'answer' => $answer->text,
            'error' => null,
            'retrieved_note_ids' => $retrieved,
            'cited_note_ids' => $answer->citedNoteIds,
            'recall' => $recall->forQuestion($question['expected_note_ids'], $retrieved),
        ];
    }

    /**
     * Embed the realm's notes that are not yet embedded with its current embeddings model; a failing note is marked failed and the rest continue.
     */
    private function embedMissing(Realm $realm): void
    {
        $modelId = $this->models->embeddings($realm)->model()->id;
        $notes = Note::query()
            ->where('realm_id', $realm->id)
            ->whereDoesntHave('embedding', fn ($query) => $query->where('status', EmbeddingStatus::Embedded)->where('provider_model_id', $modelId))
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

    /**
     * Decode the eval questions.
     *
     * @return list<array{id: string, type: string, question: string, expected_answer: string, expected_note_ids: list<string>}>
     *
     * @throws \JsonException when the questions file is not valid JSON
     */
    private function questions(): array
    {
        return json_decode(file_get_contents(base_path(self::QUESTIONS_PATH)), true, flags: JSON_THROW_ON_ERROR);
    }
}
