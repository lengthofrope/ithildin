<?php

namespace App\Graph;

use App\Models\GraphAmendment;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * The only recorder of graph amendments: each change that is not a new fact is stored and applied through the single graph write path in one transaction, so a rebuild can replay it.
 */
class GraphAmendments
{
    /**
     * @param GraphWriter $writer the single write path of the graph
     */
    public function __construct(
        private readonly GraphWriter $writer,
    ) {
    }

    /**
     * Close an open edge of the realm at the moment: record the amendment and set `valid_to` and `closed_by_amendment` on the edge, all or nothing;
     * amendments of one edge wait for each other, so two concurrent closes cannot both pass the open check and record two closes a rebuild would refuse.
     *
     * @param User $actor who closes the edge
     * @param string $edgeId the id of the edge to close
     * @param DateTimeInterface $validTo when the fact stops holding
     * @param string|null $sourceNoteId the note behind the closing, in the same realm
     *
     * @throws GraphWriteRefused when the edge is unknown, of another realm, already closed or starts at or after the moment, or the note is of another realm
     */
    public function close(User $actor, Realm $realm, string $edgeId, DateTimeInterface $validTo, ?string $sourceNoteId = null): GraphAmendment
    {
        if ($sourceNoteId !== null && ! Note::query()->whereKey($sourceNoteId)->where('realm_id', $realm->id)->exists()) {
            throw new GraphWriteRefused("Note {$sourceNoteId} is not a note of realm {$realm->id}.");
        }

        return DB::transaction(function () use ($actor, $realm, $edgeId, $validTo, $sourceNoteId): GraphAmendment {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["graph-amendment:{$edgeId}"]);

            $amendment = GraphAmendment::create([
                'realm_id' => $realm->id,
                'kind' => GraphAmendmentKind::Close,
                'edge_id' => $edgeId,
                'payload' => ['valid_to' => $validTo->format(DateTimeInterface::RFC3339_EXTENDED)],
                'actor_id' => $actor->id,
                'source_note_id' => $sourceNoteId,
            ]);

            $this->writer->writeAll([$this->change($amendment)]);

            return $amendment;
        });
    }

    /**
     * The graph change a recorded amendment makes, for applying it live or replaying it in a rebuild.
     */
    public function change(GraphAmendment $amendment, bool $replay = false): EdgeClosure
    {
        return new EdgeClosure(
            realmId: $amendment->realm_id,
            edgeId: $amendment->edge_id,
            validTo: CarbonImmutable::parse($amendment->payload['valid_to']),
            amendmentId: $amendment->id,
            replay: $replay,
        );
    }
}
