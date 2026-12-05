<?php

namespace App\Graph;

use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;

/**
 * Reads the people of a realm with their family relations, limited to what the user may see through the permission filter and to what is valid now.
 */
class PeopleDirectory
{
    private const RELATION_PHRASES = [
        'PARENT_OF' => ['out' => 'Parent of', 'in' => 'Child of'],
        'PARTNER_OF' => ['out' => 'Partner of', 'in' => 'Partner of'],
        'SIBLING_OF' => ['out' => 'Sibling of', 'in' => 'Sibling of'],
    ];

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param PermissionFilter $permissions the one permission rule for graph reads
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly PermissionFilter $permissions,
    ) {
    }

    /**
     * The people of the realm the user may see, newest first, each with the visible, still valid relations to other people.
     *
     * @return list<array{id: string, name: string, aliases: list<string>, birth_year: ?int, relations: list<array{label: string, id: string, name: string}>}>
     */
    public function people(User $user, Realm $realm): array
    {
        $now = Validity::now();
        $person = $this->permissions->visibleNode($user, $realm, 'p', $now);
        $edge = $this->permissions->cypher($user, $realm, 'm', $now);
        $relation = $this->permissions->cypher($user, $realm, 'r', $now);

        $rows = $this->connection->client()->run(
            "MATCH (p:Person) WHERE {$person->where}
            MATCH (p)-[m]-() WHERE {$edge->where}
            WITH p, min(m.valid_from) AS since
            OPTIONAL MATCH (p)-[r:PARENT_OF|PARTNER_OF|SIBLING_OF]-(q:Person) WHERE {$relation->where}
            RETURN p.id AS id, p.name AS name, p.aliases AS aliases, p.birth_year AS birth_year, since,
                collect(CASE WHEN r IS NULL THEN null ELSE {type: type(r), outgoing: startNode(r) = p, id: q.id, name: q.name} END) AS relations
            ORDER BY since DESC, name",
            [...$person->parameters, ...$edge->parameters, ...$relation->parameters],
        );

        $people = [];

        foreach ($rows as $row) {
            $people[] = [
                'id' => $row->get('id'),
                'name' => $row->get('name'),
                'aliases' => $row->get('aliases')?->toArray() ?? [],
                'birth_year' => $row->get('birth_year'),
                'relations' => array_map(fn ($relation) => [
                    'label' => self::RELATION_PHRASES[$relation['type']][$relation['outgoing'] ? 'out' : 'in'],
                    'id' => $relation['id'],
                    'name' => $relation['name'],
                ], $row->get('relations')->toArray()),
            ];
        }

        return $people;
    }
}
