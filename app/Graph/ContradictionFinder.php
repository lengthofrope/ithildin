<?php

namespace App\Graph;

use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;
use DateTimeInterface;

/**
 * Finds the open facts a proposed fact would close: for an ended fact the open edge of the same type between the same ends, for a single type the open edges of that type from the same start to another end.
 */
class ContradictionFinder
{
    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param Ontology $ontology the only reader of the ontology config
     * @param PermissionFilter $permissions the single rule for what a user may see
     * @param NodeRedirects $redirects where merged nodes of a realm live on
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly Ontology $ontology,
        private readonly PermissionFilter $permissions,
        private readonly NodeRedirects $redirects,
    ) {
    }

    /**
     * The open edges of the realm, visible to the user now, that the proposed fact closes, each with its id and a readable description; an edge that starts at or after the moment the proposed fact takes over is left out, since that fact cannot close it;
     * an end that was merged away is followed to its survivor, as the graph write path does.
     *
     * @param string $type the proposed relationship type or a synonym
     * @param string $fromId the node the proposed fact starts at
     * @param string $toId the node the proposed fact ends at
     * @param bool $ended whether the proposed fact says the fact between the two nodes no longer holds
     * @param DateTimeInterface $moment when the proposed fact takes over, the moment the closed edges end
     * @return list<array{id: string, description: string}>
     *
     * @throws UnknownOntologyType when the type is not part of the ontology
     * @throws GraphWriteRefused when the redirects of the realm form a loop
     */
    public function closes(User $user, Realm $realm, string $type, string $fromId, string $toId, bool $ended, DateTimeInterface $moment): array
    {
        $canonical = $this->ontology->canonicalRelationship($type);

        if (! $ended && ! $this->ontology->isSingle($canonical)) {
            return [];
        }

        $survivors = $this->redirects->resolve($realm->id, [$fromId, $toId]);
        $fromId = $survivors[$fromId] ?? $fromId;
        $toId = $survivors[$toId] ?? $toId;
        $edge = $this->permissions->cypher($user, $realm, 'r', Validity::now());
        $target = $ended ? 'b.id = $contradiction_to' : 'b.id <> $contradiction_to';

        $rows = $this->connection->client()->run(
            "MATCH (a {id: \$contradiction_from})-[r:`{$canonical}`]->(b)
            WHERE {$target} AND r.id IS NOT NULL AND r.valid_to IS NULL AND r.valid_from < datetime(\$contradiction_moment) AND {$edge->where}
            RETURN r.id AS id, coalesce(a.name, a.title) AS from_name, coalesce(b.name, b.title) AS to_name, toString(date(r.valid_from)) AS since
            ORDER BY r.valid_from, r.id",
            [
                ...$edge->parameters,
                'contradiction_from' => $fromId,
                'contradiction_to' => $toId,
                'contradiction_moment' => $moment->format(DateTimeInterface::RFC3339_EXTENDED),
            ],
        );

        $closes = [];

        foreach ($rows as $row) {
            $closes[] = [
                'id' => $row->get('id'),
                'description' => "{$row->get('from_name')} {$canonical} {$row->get('to_name')} (since {$row->get('since')})",
            ];
        }

        return $closes;
    }
}
