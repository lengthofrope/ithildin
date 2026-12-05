<?php

namespace App\Graph;

use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;
use App\Realms\PersonLinks;
use Carbon\CarbonImmutable;

/**
 * Reads the facts of one person: every visible relationship that holds at a moment or in a period, with the other end,
 * validity, source and whether the user may correct or hide it.
 */
class PersonFacts
{
    private const NOT_FACTS = ['MENTIONED_IN', 'SAME_AS'];

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param PermissionFilter $permissions the one permission rule for graph reads
     * @param PersonLinks $personLinks tells which person node describes the user
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly PermissionFilter $permissions,
        private readonly PersonLinks $personLinks,
    ) {
    }

    /**
     * The person and their visible facts valid at the asked moment or period, newest first; null when the user may not see the person.
     *
     * @return array{person: array{id: string, name: string, aliases: list<string>, birth_year: ?int}, facts: list<array<string, mixed>>}|null
     */
    public function for(User $user, Realm $realm, string $nodeId, Validity $validity): ?array
    {
        $person = $this->person($user, $realm, $nodeId);

        if ($person === null) {
            return null;
        }

        $edge = $this->permissions->cypher($user, $realm, 'r', $validity);
        $own = $this->personLinks->personOf($user, $realm);

        $rows = $this->connection->client()->run(
            "MATCH (p:Person {id: \$nodeId})-[r]-(o) WHERE o <> p AND NOT 'Note' IN labels(o) AND NOT type(r) IN \$skip AND {$edge->where}
            RETURN r.id AS id, type(r) AS type, startNode(r) = p AS outgoing, o.id AS other_id, coalesce(o.name, o.title) AS other_name, labels(o)[0] AS other_label,
                toString(r.valid_from) AS valid_from, toString(r.valid_to) AS valid_to, r.source_note_id AS source_note_id,
                r.import_batch_id AS import_batch_id, r.confidence AS confidence
            ORDER BY r.valid_from DESC, type, other_name",
            ['nodeId' => $nodeId, 'skip' => self::NOT_FACTS, ...$edge->parameters],
        );

        $facts = [];

        foreach ($rows as $row) {
            $about = $own !== null && ($own === $nodeId || $own === $row->get('other_id'));
            $validTo = $row->get('valid_to');

            $facts[] = [
                'id' => $row->get('id'),
                'type' => $row->get('type'),
                'outgoing' => $row->get('outgoing'),
                'other_id' => $row->get('other_id'),
                'other_name' => $row->get('other_name'),
                'other_label' => $row->get('other_label'),
                'valid_from' => $row->get('valid_from'),
                'valid_to' => $validTo,
                'closed' => $validTo !== null,
                'source_note_id' => $row->get('source_note_id'),
                'import_batch_id' => $row->get('import_batch_id'),
                'confidence' => $row->get('confidence'),
                'may_correct' => $about,
                'may_hide' => $about,
            ];
        }

        return ['person' => $person, 'facts' => $facts];
    }

    /**
     * The person when the user may see them at any time, so a person whose facts all ended stays reachable.
     *
     * @return array{id: string, name: string, aliases: list<string>, birth_year: ?int}|null
     */
    private function person(User $user, Realm $realm, string $nodeId): ?array
    {
        $ever = Validity::between(CarbonImmutable::parse('0001-01-01'), CarbonImmutable::parse('9999-12-31'));
        $visible = $this->permissions->visibleNode($user, $realm, 'p', $ever);

        $rows = $this->connection->client()->run(
            "MATCH (p:Person {id: \$nodeId}) WHERE {$visible->where} RETURN p.id AS id, p.name AS name, p.aliases AS aliases, p.birth_year AS birth_year",
            ['nodeId' => $nodeId, ...$visible->parameters],
        );
        $row = $rows->count() > 0 ? $rows->first() : null;

        if ($row === null) {
            return null;
        }

        return [
            'id' => $row->get('id'),
            'name' => $row->get('name'),
            'aliases' => $row->get('aliases')?->toArray() ?? [],
            'birth_year' => $row->get('birth_year'),
        ];
    }
}
