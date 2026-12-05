<?php

namespace App\Extraction;

use App\Models\ExtractionItem;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Models\Extraction;
use App\Permissions\PermissionFilter;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * How well extraction did over a set of reviewed notes: the share of decided items approved without edits and the nodes that duplicate an existing name.
 */
class ExtractionMetrics
{
    public const RECENT_NOTES = 50;

    /**
     * @param PermissionFilter $permissions the one rule for which notes a user may see
     */
    public function __construct(private readonly PermissionFilter $permissions)
    {
    }

    /**
     * The figures over the newest reviewed extraction of each note of a Word batch that the user may see.
     */
    public function forBatch(User $user, ImportBatch $batch): MetricsResult
    {
        $ids = $this->newestPerNote(
            Extraction::query()
                ->where('realm_id', $batch->realm_id)
                ->where('status', ExtractionStatus::Reviewed->value)
                ->whereHas('note', fn (Builder $notes) => $this->permissions->apply($notes, $user, $batch->realm)->where('import_batch_id', $batch->id)),
        )->pluck('id');

        return $this->measure($ids->all());
    }

    /**
     * The figures over the newest reviewed extraction of each of the last reviewed notes of the realm the user may see; with a moment, only extractions made up to then count.
     */
    public function forRealm(User $user, Realm $realm, ?CarbonInterface $asOf = null): MetricsResult
    {
        $ids = $this->newestPerNote(
            Extraction::query()
                ->where('realm_id', $realm->id)
                ->where('status', ExtractionStatus::Reviewed->value)
                ->when($asOf !== null, fn (Builder $extractions) => $extractions->where('created_at', '<=', $asOf))
                ->whereHas('note', fn (Builder $notes) => $this->permissions->apply($notes, $user, $realm)),
        )
            ->orderByRaw('max(id) desc')
            ->limit(self::RECENT_NOTES)
            ->pluck('id');

        return $this->measure($ids->all());
    }

    /**
     * The id of the newest extraction per note among the given ones, so a re-extracted note counts once.
     *
     * @param Builder<Extraction> $extractions
     * @return Builder<Extraction>
     */
    private function newestPerNote(Builder $extractions): Builder
    {
        return $extractions->selectRaw('max(id) as id')->groupBy('note_id');
    }

    /**
     * Count the decided items of the extractions.
     *
     * @param list<int> $extractionIds
     */
    private function measure(array $extractionIds): MetricsResult
    {
        $items = ExtractionItem::query()->whereIn('extraction_id', $extractionIds);
        $decided = (clone $items)->whereIn('status', [ExtractionItemStatus::Approved->value, ExtractionItemStatus::Rejected->value]);

        return new MetricsResult(
            reviewedNotes: count($extractionIds),
            decidedItems: (clone $decided)->count(),
            approvedWithoutEdits: (clone $decided)->where('status', ExtractionItemStatus::Approved->value)->whereNull('edited')->count(),
            duplicates: (clone $items)->where('duplicate_of_existing', true)->count(),
        );
    }
}
