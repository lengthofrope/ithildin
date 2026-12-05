<?php

namespace App\Notes;

use App\Extraction\ExtractionStatus;
use App\Extraction\ReviewQueue;
use App\Models\Extraction;
use App\Models\MergeCandidate;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Realms\RealmAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the home page shows around the note form: the greeting, the realm figures, the counters the user may open and the status of each recent note.
 */
class HomeOverview
{
    /**
     * @param ReviewQueue $queue the extractions the user may review
     * @param PermissionFilter $permissions the one rule for which notes a user may see
     * @param RealmAccess $access the rule for who may manage a realm
     */
    public function __construct(
        private readonly ReviewQueue $queue,
        private readonly PermissionFilter $permissions,
        private readonly RealmAccess $access,
    ) {
    }

    /**
     * "Good morning", "Good afternoon" or "Good evening" by the hour in the app timezone.
     */
    public function greeting(): string
    {
        $hour = Carbon::now(config('app.timezone'))->hour;

        return match (true) {
            $hour < 12 => __('Good morning'),
            $hour < 18 => __('Good afternoon'),
            default => __('Good evening'),
        };
    }

    /**
     * The realm name with the notes the user may see and the members of the realm.
     */
    public function lede(User $user, Realm $realm): string
    {
        $notes = $this->permissions->notes($user, $realm)->count();
        $members = $realm->memberships()->count();

        return implode(' · ', [
            $realm->name,
            trans_choice(':count note|:count notes', $notes),
            trans_choice(':count member|:count members', $members),
        ]);
    }

    /**
     * The counters the user may open, keyed `review`, `extracting` and (realm admins only) `merge`.
     *
     * @return array<string, array{label: string, count: int, url: string}>
     */
    public function counters(User $user, Realm $realm): array
    {
        $counters = [
            'review' => ['label' => __('Notes to review'), 'count' => $this->queue->count($user, $realm), 'url' => route('review.index')],
            'extracting' => ['label' => __('Extracting'), 'count' => $this->extracting($user, $realm), 'url' => route('review.index')],
        ];

        if ($this->access->mayManageMembers($user, $realm)) {
            $counters['merge'] = [
                'label' => __('Merge candidates'),
                'count' => MergeCandidate::query()->where('realm_id', $realm->id)->where('status', MergeCandidate::OPEN)->count(),
                'url' => route('admin.merge-candidates.index'),
            ];
        }

        return $counters;
    }

    /**
     * The status badge of each note by note id: `key` for styling and `label` for reading.
     *
     * @param Collection<int, Note> $notes
     * @return array<string, array{key: string, label: string}>
     */
    public function statuses(Collection $notes): array
    {
        if ($notes->isEmpty()) {
            return [];
        }

        $latest = Extraction::query()
            ->select(['id', 'note_id', 'status'])
            ->whereIn('note_id', $notes->pluck('id'))
            ->orderBy('id')
            ->get()
            ->keyBy('note_id');

        return $notes->mapWithKeys(fn (Note $note) => [$note->id => $this->status($note, $latest->get($note->id)?->status)])->all();
    }

    /**
     * The number of the user's notes in the realm whose extraction is queued or running.
     */
    private function extracting(User $user, Realm $realm): int
    {
        return Extraction::query()
            ->where('realm_id', $realm->id)
            ->whereIn('status', [ExtractionStatus::Queued->value, ExtractionStatus::Running->value])
            ->whereHas('note', fn ($notes) => $notes->where('author_id', $user->id))
            ->distinct()
            ->count('note_id');
    }

    /**
     * The badge of one note: its newest extraction decides while it is queued, running, proposed or reviewed, otherwise the embedding status does.
     *
     * @return array{key: string, label: string}
     */
    private function status(Note $note, ?ExtractionStatus $extraction): array
    {
        return match ($extraction) {
            ExtractionStatus::Queued, ExtractionStatus::Running => ['key' => 'extracting', 'label' => __('Extracting')],
            ExtractionStatus::Proposed => ['key' => 'needs-review', 'label' => __('Needs review')],
            ExtractionStatus::Reviewed => ['key' => 'in-graph', 'label' => __('In graph')],
            default => ['key' => $this->embeddingKey($note->embeddingStatus()), 'label' => $note->embeddingStatus()->label()],
        };
    }

    /**
     * The style key of an embedding status.
     */
    private function embeddingKey(EmbeddingStatus $status): string
    {
        return match ($status) {
            EmbeddingStatus::Embedded => 'searchable',
            EmbeddingStatus::Failed => 'failed',
            EmbeddingStatus::Pending => 'embedding',
        };
    }
}
