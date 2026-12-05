<?php

namespace App\RealmLinks;

use App\Graph\Neo4jConnection;
use App\Graph\Ontology;
use App\Imports\NameNormaliser;
use App\Models\RealmLink;
use App\Models\SameAsProposal;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued job that proposes a SAME_AS for every pair of nodes of a link's two realms with the same label and an equal normalised name or a shared alias; pairs a proposal of the same realms already decided, and pairs already proposed for the link, are skipped.
 */
class ProposeSameAs implements ShouldQueue
{
    use Queueable;

    /**
     * @param int $realmLinkId the link whose realms to pair
     */
    public function __construct(public readonly int $realmLinkId)
    {
        $this->afterCommit();
    }

    /**
     * Propose the pairs of an active link; an unlinked or deleted link proposes nothing.
     */
    public function handle(Neo4jConnection $connection, NameNormaliser $normaliser, Ontology $ontology): void
    {
        $link = RealmLink::query()->find($this->realmLinkId);

        if ($link === null || ! $link->isActive()) {
            return;
        }

        $labels = array_values(array_filter($ontology->labels(), fn (string $label): bool => $label !== 'Note'));
        $decided = $this->decidedPairs($link);
        $nodesA = $this->nodes($connection, $normaliser, $labels, $link->realm_a_id);
        $byTerm = [];

        foreach ($this->nodes($connection, $normaliser, $labels, $link->realm_b_id) as $node) {
            foreach ($node['terms'] as $term) {
                $byTerm[$node['label']][$term][$node['id']] = $node;
            }
        }

        foreach ($nodesA as $nodeA) {
            $matches = [];

            foreach ($nodeA['terms'] as $term) {
                $matches += $byTerm[$nodeA['label']][$term] ?? [];
            }

            foreach ($matches as $nodeB) {
                if (isset($decided["{$nodeA['id']}|{$nodeB['id']}"])) {
                    continue;
                }

                SameAsProposal::query()->firstOrCreate(
                    ['realm_link_id' => $link->id, 'node_a_id' => $nodeA['id'], 'node_b_id' => $nodeB['id']],
                    ['label' => $nodeA['label'], 'name_a' => $nodeA['name'], 'name_b' => $nodeB['name']],
                );
            }
        }
    }

    /**
     * The node pairs any link of the same two realms has a decided proposal for, keyed "nodeA|nodeB".
     *
     * @return array<string, true>
     */
    private function decidedPairs(RealmLink $link): array
    {
        return SameAsProposal::query()
            ->whereIn('realm_link_id', RealmLink::query()->where('realm_a_id', $link->realm_a_id)->where('realm_b_id', $link->realm_b_id)->select('id'))
            ->where('status', '!=', SameAsProposal::OPEN)
            ->get(['node_a_id', 'node_b_id'])
            ->mapWithKeys(fn (SameAsProposal $proposal) => ["{$proposal->node_a_id}|{$proposal->node_b_id}" => true])
            ->all();
    }

    /**
     * The entity nodes of the realm (nodes of an ontology label other than Note) with their label, name and the normalised forms of name and aliases.
     *
     * @param list<string> $labels the entity labels
     * @return list<array{id: string, label: string, name: string, terms: list<string>}>
     */
    private function nodes(Neo4jConnection $connection, NameNormaliser $normaliser, array $labels, int $realmId): array
    {
        $rows = $connection->client()->run(
            'MATCH (n {realm_id: $realmId}) WHERE labels(n)[0] IN $labels AND coalesce(n.name, n.title) IS NOT NULL '
            .'RETURN n.id AS id, labels(n)[0] AS label, coalesce(n.name, n.title) AS name, coalesce(n.aliases, []) AS aliases ORDER BY id',
            ['realmId' => $realmId, 'labels' => $labels],
        );
        $nodes = [];

        foreach ($rows as $row) {
            $terms = array_map($normaliser->normalise(...), [(string) $row->get('name'), ...$row->get('aliases')->toArray()]);

            $nodes[] = [
                'id' => $row->get('id'),
                'label' => $row->get('label'),
                'name' => (string) $row->get('name'),
                'terms' => array_values(array_unique(array_filter($terms, fn (string $term) => $term !== ''))),
            ];
        }

        return $nodes;
    }
}
