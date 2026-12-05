<?php

namespace App\Graph;

use App\Models\GraphAmendment;
use App\Models\NodeRedirect;
use App\Models\Note;
use App\Models\Realm;
use App\Models\RealmLink;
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
     * @param NodeRedirects $redirects where merged nodes of a realm live on
     */
    public function __construct(
        private readonly GraphWriter $writer,
        private readonly NodeRedirects $redirects,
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
        return $this->closeAll($actor, $realm, [$edgeId], $validTo, $sourceNoteId)[0];
    }

    /**
     * Close open edges of the realm at the moment: record one amendment per edge and write the given facts, then every closure, in one graph transaction, all or nothing;
     * the locks of the edges are taken in a fixed order, so concurrent closes of the same edges wait for each other without deadlock; an empty edge list writes the facts and records nothing.
     *
     * @param User $actor who closes the edges
     * @param list<string> $edgeIds the ids of the edges to close
     * @param DateTimeInterface $validTo when the facts stop holding
     * @param string|null $sourceNoteId the note behind the closing, in the same realm
     * @param list<GraphWrite> $writes facts written before the closures in the same graph transaction, such as the fact that replaces the closed ones
     * @return list<GraphAmendment> the recorded amendments, in the order of the edge ids
     *
     * @throws GraphWriteRefused when an edge is unknown, of another realm, already closed or starts at or after the moment, a write is refused, or the note is of another realm
     */
    public function closeAll(User $actor, Realm $realm, array $edgeIds, DateTimeInterface $validTo, ?string $sourceNoteId = null, array $writes = []): array
    {
        if ($sourceNoteId !== null && ! Note::query()->whereKey($sourceNoteId)->where('realm_id', $realm->id)->exists()) {
            throw new GraphWriteRefused("Note {$sourceNoteId} is not a note of realm {$realm->id}.");
        }

        $edgeIds = array_values(array_unique($edgeIds));
        $locks = array_map(fn (string $edgeId): string => "graph-amendment:{$edgeId}", $edgeIds);
        sort($locks);

        return DB::transaction(function () use ($actor, $realm, $edgeIds, $validTo, $sourceNoteId, $writes, $locks): array {
            $this->takeLocks($locks);

            $amendments = array_map(fn (string $edgeId): GraphAmendment => GraphAmendment::create([
                'realm_id' => $realm->id,
                'kind' => GraphAmendmentKind::Close,
                'edge_id' => $edgeId,
                'payload' => ['valid_to' => $validTo->format(DateTimeInterface::RFC3339_EXTENDED)],
                'source_note_id' => $sourceNoteId,
                'actor_id' => $actor->id,
            ]), $edgeIds);

            $this->writer->writeAll([...$writes, ...array_map(fn (GraphAmendment $amendment) => $this->change($amendment), $amendments)]);

            return $amendments;
        });
    }

    /**
     * Add names to the aliases of a node of the realm: record the amendment and add every name the node does not carry yet (normalised) as name or alias, all or nothing;
     * writes that belong with the alias, such as the fact of a review link, go first in the same graph transaction, so a refused alias leaves none of them behind;
     * it takes the node lock of the node and of the survivor it was merged into, so a merge of that node waits for it and reads its names afterwards;
     * a merge that redirected the node elsewhere between reading the redirects and taking the locks refuses the alias, so the caller rolls back and tries again.
     *
     * @param User $actor who adds the names
     * @param string $nodeId the id of the node
     * @param list<string> $names the names to add
     * @param list<GraphWrite> $writes facts written before the alias in the same graph transaction
     *
     * @throws GraphWriteRefused when the node is unknown or of another realm, was merged meanwhile, or a write is refused
     * @throws UnknownOntologyType when a write or the aliases do not fit the ontology
     */
    public function alias(User $actor, Realm $realm, string $nodeId, array $names, array $writes = []): GraphAmendment
    {
        $locks = $this->nodeLocks([$nodeId, ...array_values($this->redirects->resolve($realm->id, [$nodeId]))]);

        return $this->record(
            $realm,
            $actor,
            GraphAmendmentKind::Alias,
            ['node_ids' => [$nodeId], 'payload' => ['names' => array_values($names)]],
            $locks,
            $writes,
            fn () => $this->refuseUnlockedTarget($realm, $nodeId, $locks),
        );
    }

    /**
     * Refuse when the node now resolves to a survivor whose node lock was not taken, because a merge redirected it after the locks were chosen.
     *
     * @param list<string> $locks the locks taken for the node
     *
     * @throws GraphWriteRefused when the node was merged meanwhile
     */
    private function refuseUnlockedTarget(Realm $realm, string $nodeId, array $locks): void
    {
        $target = $this->redirects->resolve($realm->id, [$nodeId])[$nodeId] ?? $nodeId;

        if (! in_array(self::nodeLock($target), $locks, true)) {
            throw new GraphWriteRefused('The node was merged meanwhile; try again.');
        }
    }

    /**
     * Fold the removed node into the survivor, inside the caller's transaction after lockNodes() of both: record an alias amendment with the removed node's names and the redirect of its id, move its edges onto the survivor, delete it and add its names to the survivor's aliases, all or nothing.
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
     * Join a node of the link's first realm to a node of its second realm with a reviewed SAME_AS: record the amendment in the first realm and write the edge, all or nothing;
     * amendments of one link wait for each other, so an approval cannot slip past an unlink.
     *
     * @param User $actor the global admin who approved the pair
     * @param string $nodeAId the node in the link's first realm
     * @param string $nodeBId the node in the link's second realm
     *
     * @throws GraphWriteRefused when the link is not active or the nodes do not fit it
     */
    public function sameAs(User $actor, RealmLink $link, string $nodeAId, string $nodeBId): GraphAmendment
    {
        return $this->record($link->realmA, $actor, GraphAmendmentKind::SameAs, [
            'node_ids' => [$nodeAId, $nodeBId],
            'payload' => [
                'realm_link_id' => $link->id,
                'linked_realm_id' => $link->realm_b_id,
                'author_id' => $actor->id,
                'valid_from' => CarbonImmutable::now()->format(DateTimeInterface::RFC3339_EXTENDED),
            ],
        ], [self::linkLock($link->id)]);
    }

    /**
     * Close every open SAME_AS of the link at the moment: record the unlink amendment in the link's first realm and close the edges, all or nothing.
     *
     * @param User $actor the global admin who unlinked the realms
     * @param DateTimeInterface $validTo when the SAME_AS edges stop holding
     */
    public function unlink(User $actor, RealmLink $link, DateTimeInterface $validTo): GraphAmendment
    {
        return $this->record($link->realmA, $actor, GraphAmendmentKind::Unlink, [
            'payload' => [
                'realm_link_id' => $link->id,
                'linked_realm_id' => $link->realm_b_id,
                'valid_to' => $validTo->format(DateTimeInterface::RFC3339_EXTENDED),
            ],
        ], [self::linkLock($link->id)]);
    }

    /**
     * Hide an edge of the realm for everyone but the user and admins: record the amendment and set `hidden_for`, all or nothing; amendments of one edge wait for each other.
     *
     * @param User $actor who hides the edge
     * @param string $edgeId the id of the edge to hide
     * @param User $hiddenFor the only user besides admins who still sees the edge
     * @param (callable(): void)|null $locked a check run once the edge lock is held, before anything is recorded
     *
     * @throws GraphWriteRefused when the edge is unknown, of another realm or a SAME_AS, or the check refuses
     */
    public function hide(User $actor, Realm $realm, string $edgeId, User $hiddenFor, ?callable $locked = null): GraphAmendment
    {
        return $this->record($realm, $actor, GraphAmendmentKind::Hide, ['edge_id' => $edgeId, 'payload' => ['hidden_for' => $hiddenFor->id]], ["graph-amendment:{$edgeId}"], [], $locked);
    }

    /**
     * Show a hidden edge of the realm to everyone who may see it again: record the amendment and remove `hidden_for`, all or nothing.
     *
     * @param User $actor who shows the edge again
     * @param string $edgeId the id of the edge to show
     * @param (callable(): void)|null $locked a check run once the edge lock is held, before anything is recorded
     *
     * @throws GraphWriteRefused when the edge is unknown, of another realm or a SAME_AS, or the check refuses
     */
    public function unhide(User $actor, Realm $realm, string $edgeId, ?callable $locked = null): GraphAmendment
    {
        return $this->record($realm, $actor, GraphAmendmentKind::Unhide, ['edge_id' => $edgeId, 'payload' => []], ["graph-amendment:{$edgeId}"], [], $locked);
    }

    /**
     * The name of the advisory lock that every amendment of the realm link takes.
     */
    public static function linkLock(int $realmLinkId): string
    {
        return "graph-amendment:realm-link:{$realmLinkId}";
    }

    /**
     * Take the node locks of the nodes until the surrounding database transaction ends, so alias amendments and merges of them run one after the other; call it inside a transaction.
     *
     * @param list<string> $nodeIds
     */
    public function lockNodes(array $nodeIds): void
    {
        $this->takeLocks($this->nodeLocks($nodeIds));
    }

    /**
     * The name of the advisory lock that every alias amendment and merge of the node takes.
     */
    public static function nodeLock(string $nodeId): string
    {
        return "graph-amendment:node:{$nodeId}";
    }

    /**
     * The node locks of the nodes, each once and in a fixed order, so two callers locking the same nodes cannot deadlock.
     *
     * @param list<string> $nodeIds
     * @return list<string>
     */
    private function nodeLocks(array $nodeIds): array
    {
        $locks = array_unique(array_map(self::nodeLock(...), $nodeIds));
        sort($locks);

        return $locks;
    }

    /**
     * Take the advisory locks in the given order until the surrounding database transaction ends.
     *
     * @param list<string> $locks
     */
    private function takeLocks(array $locks): void
    {
        foreach ($locks as $lock) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [$lock]);
        }
    }

    /**
     * Record an amendment and apply its graph change in one database transaction; amendments of the same edge or node wait for each other.
     *
     * @param array<string, mixed> $attributes the columns of the amendment besides realm, kind and actor
     * @param list<string> $locks the advisory locks of what the amendment touches, in a fixed order, so concurrent amendments of it run one after the other
     * @param list<GraphWrite> $writes facts written before the amendment's change in the same graph transaction
     * @param (callable(): void)|null $locked a check run once the locks are held, before anything is recorded
     */
    private function record(Realm $realm, User $actor, GraphAmendmentKind $kind, array $attributes, array $locks, array $writes = [], ?callable $locked = null): GraphAmendment
    {
        return DB::transaction(function () use ($realm, $actor, $kind, $attributes, $locks, $writes, $locked): GraphAmendment {
            $this->takeLocks($locks);

            if ($locked !== null) {
                $locked();
            }

            $amendment = GraphAmendment::create([...$attributes, 'realm_id' => $realm->id, 'kind' => $kind, 'actor_id' => $actor->id]);

            $this->writer->writeAll([...$writes, $this->change($amendment)]);

            return $amendment;
        });
    }

    /**
     * The graph change a recorded amendment makes, for applying it live or replaying it in a rebuild.
     */
    public function change(GraphAmendment $amendment, bool $replay = false): EdgeClosure|AliasAddition|SameAsLink|SameAsClosure|EdgeHiding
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
            GraphAmendmentKind::SameAs => new SameAsLink(
                realmId: $amendment->realm_id,
                linkedRealmId: $amendment->payload['linked_realm_id'],
                realmLinkId: $amendment->payload['realm_link_id'],
                fromId: $amendment->node_ids[0],
                toId: $amendment->node_ids[1],
                authorId: $amendment->payload['author_id'],
                validFrom: CarbonImmutable::parse($amendment->payload['valid_from']),
                amendmentId: $amendment->id,
                replay: $replay,
            ),
            GraphAmendmentKind::Hide, GraphAmendmentKind::Unhide => new EdgeHiding(
                realmId: $amendment->realm_id,
                edgeId: $amendment->edge_id,
                hiddenFor: $amendment->kind === GraphAmendmentKind::Hide ? $amendment->payload['hidden_for'] : null,
                amendmentId: $amendment->id,
                replay: $replay,
            ),
            GraphAmendmentKind::Unlink => new SameAsClosure(
                realmId: $amendment->realm_id,
                realmLinkId: $amendment->payload['realm_link_id'],
                validTo: CarbonImmutable::parse($amendment->payload['valid_to']),
                amendmentId: $amendment->id,
            ),
        };
    }
}
