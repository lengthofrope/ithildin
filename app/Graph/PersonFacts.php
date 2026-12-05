<?php

namespace App\Graph;

use App\Models\Realm;
use App\Models\RealmLink;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;
use App\Realms\PersonLinks;
use App\Realms\RealmAccess;
use Carbon\CarbonImmutable;

/**
 * Reads the facts of one person: every visible relationship that holds at a moment or in a period, with the other end,
 * realm, validity, source, whether it is hidden and whether the user may correct or hide it; through a valid SAME_AS of an active realm link it
 * also reads the linked person's facts in the other realm, only for members of that realm and with their role there.
 */
class PersonFacts
{
    private const NOT_FACTS = ['MENTIONED_IN', 'SAME_AS'];

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param PermissionFilter $permissions the one permission rule for graph reads
     * @param PersonLinks $personLinks tells which person node describes the user
     * @param RealmAccess $access the rule for who may be in which realm
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly PermissionFilter $permissions,
        private readonly PersonLinks $personLinks,
        private readonly RealmAccess $access,
    ) {
    }

    /**
     * The person and their visible facts valid at the asked moment or period, newest first per realm, followed by the facts of the persons a valid SAME_AS of an active link joins them to in realms the user may be in; null when the user may not see the person.
     *
     * @return array{person: array{id: string, name: string, aliases: list<string>, birth_year: ?int}, facts: list<array<string, mixed>>}|null
     */
    public function for(User $user, Realm $realm, string $nodeId, Validity $validity): ?array
    {
        $person = $this->person($user, $realm, $nodeId);

        if ($person === null) {
            return null;
        }

        $facts = $this->facts($user, $realm, $nodeId, $validity);

        foreach ($this->linkedPersons($realm, $nodeId, $validity) as [$linkedRealm, $linkedId]) {
            if ($this->access->allows($user, $linkedRealm)) {
                $facts = [...$facts, ...$this->facts($user, $linkedRealm, $linkedId, $validity)];
            }
        }

        return ['person' => $person, 'facts' => $facts];
    }

    /**
     * The visible facts of the person node in the realm valid at the asked moment or period, newest first, read with the user's role in that realm.
     *
     * @return list<array<string, mixed>>
     */
    private function facts(User $user, Realm $realm, string $nodeId, Validity $validity): array
    {
        $edge = $this->permissions->cypher($user, $realm, 'r', $validity);
        $own = $this->personLinks->personOf($user, $realm);

        $rows = $this->connection->client()->run(
            "MATCH (p:Person {id: \$nodeId, realm_id: \$realmId})-[r]-(o) WHERE o <> p AND NOT 'Note' IN labels(o) AND NOT type(r) IN \$skip AND {$edge->where}
            RETURN r.id AS id, type(r) AS type, startNode(r) = p AS outgoing, o.id AS other_id, coalesce(o.name, o.title) AS other_name, labels(o)[0] AS other_label,
                toString(r.valid_from) AS valid_from, toString(r.valid_to) AS valid_to, r.source_note_id AS source_note_id,
                r.import_batch_id AS import_batch_id, r.confidence AS confidence, r.hidden_for IS NOT NULL AS hidden
            ORDER BY r.valid_from DESC, type, other_name",
            ['nodeId' => $nodeId, 'realmId' => $realm->id, 'skip' => self::NOT_FACTS, ...$edge->parameters],
        );

        $facts = [];

        foreach ($rows as $row) {
            $about = $own !== null && $row->get('id') !== null && ($own === $nodeId || $own === $row->get('other_id'));
            $validTo = $row->get('valid_to');

            $facts[] = [
                'id' => $row->get('id'),
                'type' => $row->get('type'),
                'outgoing' => $row->get('outgoing'),
                'other_id' => $row->get('other_id'),
                'other_name' => $row->get('other_name'),
                'other_label' => $row->get('other_label'),
                'realm_id' => $realm->id,
                'realm_name' => $realm->name,
                'valid_from' => $row->get('valid_from'),
                'valid_to' => $validTo,
                'closed' => $validTo !== null,
                'source_note_id' => $row->get('source_note_id'),
                'import_batch_id' => $row->get('import_batch_id'),
                'confidence' => $row->get('confidence'),
                'hidden' => $row->get('hidden'),
                'may_correct' => $about,
                'may_hide' => $about,
            ];
        }

        return $facts;
    }

    /**
     * The persons in other realms that a SAME_AS of an active link of the realm, valid at the asked moment or period, joins the person to, with their realm.
     *
     * @return list<array{0: Realm, 1: string}>
     */
    private function linkedPersons(Realm $realm, string $nodeId, Validity $validity): array
    {
        $links = RealmLink::query()
            ->whereNull('unlinked_at')
            ->where(fn ($query) => $query->where('realm_a_id', $realm->id)->orWhere('realm_b_id', $realm->id))
            ->get();

        if ($links->isEmpty()) {
            return [];
        }

        $valid = $validity->cypher('s');
        $rows = $this->connection->client()->run(
            "MATCH (p:Person {id: \$nodeId, realm_id: \$realmId})-[s:SAME_AS]-(t:Person) WHERE s.realm_link_id IN \$linkIds AND t.realm_id <> \$realmId AND {$valid->where}
            RETURN DISTINCT t.id AS id, t.realm_id AS realm_id ORDER BY realm_id, id",
            ['nodeId' => $nodeId, 'realmId' => $realm->id, 'linkIds' => $links->pluck('id')->all(), ...$valid->parameters],
        );
        $realms = Realm::query()->whereIn('id', $links->flatMap(fn (RealmLink $link) => [$link->realm_a_id, $link->realm_b_id])->all())->get()->keyBy('id');
        $linked = [];

        foreach ($rows as $row) {
            $linkedRealm = $realms->get($row->get('realm_id'));

            if ($linkedRealm !== null) {
                $linked[] = [$linkedRealm, $row->get('id')];
            }
        }

        return $linked;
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
