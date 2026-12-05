<?php

namespace App\Graph;

use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;
use App\Realms\PersonLinks;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The one rule for which facts a member may correct or hide: a fact is about a member when one of its ends is the person node linked to them in the realm and they see it; MENTIONED_IN and SAME_AS edges are no facts.
 */
class FactsAboutMembers
{
    private const NOT_FACTS = ['MENTIONED_IN', 'SAME_AS'];

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param PermissionFilter $permissions the single rule for what a user may see
     * @param PersonLinks $personLinks which person node describes a member
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly PermissionFilter $permissions,
        private readonly PersonLinks $personLinks,
    ) {
    }

    /**
     * The fact with the edge id when it is about the member in the realm, open or closed, with both ends and the end that is the member's person.
     *
     * @return array{id: string, type: string, from_id: string, to_id: string, from_label: string, to_label: string, from_name: string, to_name: string, visibility: string, valid_from: string, closed: bool, hidden: bool, person_id: string}
     *
     * @throws AuthorizationException when the member has no linked person, does not see the edge in the realm, neither end is their person or the edge is no fact
     */
    public function fact(User $member, Realm $realm, string $edgeId): array
    {
        $person = $this->personLinks->personOf($member, $realm) ?? throw new AuthorizationException('You can only change facts about yourself.');
        $ever = Validity::between(CarbonImmutable::parse('0001-01-01'), CarbonImmutable::parse('9999-12-31'));
        $edge = $this->permissions->cypher($member, $realm, 'r', $ever);

        $rows = $this->connection->client()->run(
            "MATCH (a)-[r {id: \$id, realm_id: \$realmId}]->(b) WHERE (a.id = \$person OR b.id = \$person) AND NOT type(r) IN \$notFacts AND {$edge->where}
            RETURN r.id AS id, type(r) AS type, a.id AS from_id, b.id AS to_id, labels(a)[0] AS from_label, labels(b)[0] AS to_label,
                coalesce(a.name, a.title) AS from_name, coalesce(b.name, b.title) AS to_name, r.visibility AS visibility,
                toString(r.valid_from) AS valid_from, r.valid_to IS NOT NULL AS closed, r.hidden_for IS NOT NULL AS hidden LIMIT 1",
            [...$edge->parameters, 'id' => $edgeId, 'realmId' => $realm->id, 'person' => $person, 'notFacts' => self::NOT_FACTS],
        );

        if ($rows->isEmpty()) {
            throw new AuthorizationException('You can only change facts about yourself.');
        }

        $row = $rows->first();

        return [
            'id' => $row->get('id'),
            'type' => $row->get('type'),
            'from_id' => $row->get('from_id'),
            'to_id' => $row->get('to_id'),
            'from_label' => $row->get('from_label'),
            'to_label' => $row->get('to_label'),
            'from_name' => (string) $row->get('from_name'),
            'to_name' => (string) $row->get('to_name'),
            'visibility' => $row->get('visibility'),
            'valid_from' => $row->get('valid_from'),
            'closed' => $row->get('closed'),
            'hidden' => $row->get('hidden'),
            'person_id' => $person,
        ];
    }
}
