<?php

namespace App\Graph;

use App\Models\GraphAmendment;
use App\Models\NodeRedirect;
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

        return $this->record($realm, $actor, GraphAmendmentKind::Close, [
            'edge_id' => $edgeId,
            'payload' => ['valid_to' => $validTo->format(DateTimeInterface::RFC3339_EXTENDED)],
            'source_note_id' => $sourceNoteId,
        ], "graph-amendment:{$edgeId}");
    }

    /**
     * Add names to the aliases of a node of the realm: record the amendment and add every name the node does not carry yet (normalised) as name or alias, all or nothing;
     * writes that belong with the alias, such as the fact of a review link, go first in the same graph transaction, so a refused alias leaves none of them behind.
     *
     * @param User $actor who adds the names
     * @param string $nodeId the id of the node
     * @param list<string> $names the names to add
     * @param list<GraphWrite> $writes facts written before the alias in the same graph transaction
     *
     * @throws GraphWriteRefused when the node is unknown or of another realm, or a write is refused
     * @throws UnknownOntologyType when a write or the aliases do not fit the ontology
     */
    public function alias(User $actor, Realm $realm, string $nodeId, array $names, array $writes = []): GraphAmendment
    {
        return $this->record($realm, $actor, GraphAmendmentKind::Alias, ['node_ids' => [$nodeId], 'payload' => ['names' => array_values($names)]], self::nodeLock($nodeId), $writes);
    }

    /**
     * Fold the removed node into the survivor: record an alias amendment with the removed node's names and the redirect of its id, move its edges onto the survivor, delete it and add its names to the survivor's aliases, all or nothing.
     *
     * @param User $actor who merges the nodes
     * @param string $survivorId the node that stays
     * @param string $removedId the node that is folded into it
     * @param list<string> $names the name and aliases of the removed node
     *
     * @throws GraphWriteRefused when a node is missing, of another realm or of another label than the other
     */
    public function merge(User $actor, Realm $realm, string $survivorId, string $removedId, array $names): GraphAmendment
    {
        return DB::transaction(function () use ($actor, $realm, $survivorId, $removedId, $names): GraphAmendment {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["graph-amendment:merge:{$realm->id}"]);

            $amendment = GraphAmendment::create([
                'realm_id' => $realm->id,
                'kind' => GraphAmendmentKind::Alias,
                'node_ids' => [$survivorId, $removedId],
                'payload' => ['names' => array_values($names)],
                'actor_id' => $actor->id,
            ]);

            NodeRedirect::create(['realm_id' => $realm->id, 'from_id' => $removedId, 'to_id' => $survivorId, 'amendment_id' => $amendment->id]);

            $this->writer->writeAll([new NodeMergeChange($realm->id, $survivorId, $removedId), $this->change($amendment)]);

            return $amendment;
        });
    }

    /**
     * The name of the advisory lock that every amendment of the node takes, so amendments and merges of one node run one after the other.
     */
    public static function nodeLock(string $nodeId): string
    {
        return "graph-amendment:node:{$nodeId}";
    }

    /**
     * Record an amendment and apply its graph change in one database transaction; amendments of the same edge or node wait for each other.
     *
     * @param array<string, mixed> $attributes the columns of the amendment besides realm, kind and actor
     * @param string $lock the advisory lock of what the amendment touches, so concurrent amendments of it run one after the other
     * @param list<GraphWrite> $writes facts written before the amendment's change in the same graph transaction
     */
    private function record(Realm $realm, User $actor, GraphAmendmentKind $kind, array $attributes, string $lock, array $writes = []): GraphAmendment
    {
        return DB::transaction(function () use ($realm, $actor, $kind, $attributes, $lock, $writes): GraphAmendment {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [$lock]);

            $amendment = GraphAmendment::create([...$attributes, 'realm_id' => $realm->id, 'kind' => $kind, 'actor_id' => $actor->id]);

            $this->writer->writeAll([...$writes, $this->change($amendment)]);

            return $amendment;
        });
    }

    /**
     * The graph change a recorded amendment makes, for applying it live or replaying it in a rebuild.
     */
    public function change(GraphAmendment $amendment, bool $replay = false): EdgeClosure|AliasAddition
    {
        return match ($amendment->kind) {
            GraphAmendmentKind::Close => new EdgeClosure(
                realmId: $amendment->realm_id,
                edgeId: $amendment->edge_id,
                validTo: CarbonImmutable::parse($amendment->payload['valid_to']),
                amendmentId: $amendment->id,
                replay: $replay,
            ),
            GraphAmendmentKind::Alias => new AliasAddition(
                realmId: $amendment->realm_id,
                nodeId: $amendment->node_ids[0],
                names: $amendment->payload['names'],
                amendmentId: $amendment->id,
                replay: $replay,
            ),
        };
    }
}
