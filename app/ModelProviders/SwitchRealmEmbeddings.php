<?php

namespace App\ModelProviders;

use App\Extraction\EmbedEntityNames;
use App\Graph\NoteGraphWriter;
use App\Models\EmbeddingSwitch;
use App\Models\ModelRoleDefault;
use App\Models\RealmModelSetting;
use App\Notes\NoteEmbedder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Queued job that embeds every note of a realm with the target model of its embedding switch and moves the realm to it once all notes are embedded; until then the realm keeps searching its old model (ADR-024).
 */
class SwitchRealmEmbeddings implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    /**
     * @param int $switchId The embedding switch to carry out.
     */
    public function __construct(public readonly int $switchId)
    {
        $this->afterCommit();
    }

    /**
     * Embed the notes that have no chunks of the target yet, one by one, counting failures instead of stopping; then move the realm to the target, or mark the switch failed with the old model still active.
     */
    public function handle(ModelClientFactory $models, NoteEmbedder $embedder, NoteGraphWriter $graph): void
    {
        $switch = EmbeddingSwitch::query()->find($this->switchId);

        if ($switch === null || ! $switch->status->isOpen()) {
            return;
        }

        $realm = $switch->realm;
        $targetId = $switch->to_provider_model_id;
        $client = $models->pendingEmbeddings($realm);
        $pending = $embedder->notesWithout($realm, $targetId);
        $total = $embedder->countNotes($realm);

        $switch->update([
            'status' => EmbeddingSwitchStatus::Running,
            'started_at' => $switch->started_at ?? now(),
            'total' => $total,
            'embedded' => $total - $pending->count(),
            'failed' => 0,
            'error' => null,
        ]);

        foreach ($pending as $note) {
            try {
                $embedder->embedWith($note, $client);
                $switch->increment('embedded');
            } catch (Throwable $failure) {
                $switch->increment('failed');
                $switch->error ??= $failure->getMessage();
            }
        }

        $missing = $embedder->notesWithout($realm, $targetId)->count();

        if ($switch->failed > 0 || $missing > 0) {
            $this->markFailed($switch, $switch->error ?? "{$missing} notes are not embedded with the new model yet.");

            return;
        }

        $this->finish($switch, $embedder, $graph);
    }

    /**
     * Mark the switch failed after an unexpected error, leaving the old model active.
     */
    public function failed(Throwable $failure): void
    {
        $switch = EmbeddingSwitch::query()->find($this->switchId);

        if ($switch !== null && $switch->status->isOpen()) {
            $this->markFailed($switch, $failure->getMessage());
        }
    }

    /**
     * Point the realm at the target, removing the pin when the target is the default, mark the notes and the switch done, then drop the realm's chunks of other models and queue its entity names for the new model.
     */
    private function finish(EmbeddingSwitch $switch, NoteEmbedder $embedder, NoteGraphWriter $graph): void
    {
        $realm = $switch->realm;
        $targetId = $switch->to_provider_model_id;

        DB::transaction(function () use ($switch, $embedder, $realm, $targetId): void {
            $default = ModelRoleDefault::query()->where('role', ModelRole::Embeddings)->value('provider_model_id');
            $setting = RealmModelSetting::query()->where('realm_id', $realm->id)->where('role', ModelRole::Embeddings);

            if ($default === $targetId) {
                $setting->delete();
            } else {
                RealmModelSetting::query()->updateOrCreate(
                    ['realm_id' => $realm->id, 'role' => ModelRole::Embeddings],
                    ['provider_model_id' => $targetId],
                );
            }

            $embedder->adopt($realm, $targetId);
            $switch->update(['status' => EmbeddingSwitchStatus::Done, 'finished_at' => now()]);
        });

        $graph->deleteChunksExcept($realm->id, $targetId);
        EmbedEntityNames::dispatch($realm->id);
    }

    /**
     * Close the switch as failed with the reason.
     */
    private function markFailed(EmbeddingSwitch $switch, string $error): void
    {
        $switch->update(['status' => EmbeddingSwitchStatus::Failed, 'error' => $error, 'finished_at' => now()]);
    }
}
