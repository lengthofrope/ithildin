<?php

namespace App\Graph;

use App\Models\NoteFact;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteCapture;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Enters people and facts by hand: every entry becomes an immutable manual note, a stored fact for rebuilds and a write through the single graph write path.
 */
class ManualEntry
{
    private const NOTE_LABEL = 'Note';

    /**
     * @param RealmAccess $access the rule for who may write to which realm
     * @param NoteCapture $capture the write path of notes
     * @param GraphWriter $writer the single write path of the graph
     * @param Ontology $ontology the only reader of the ontology config
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param PermissionFilter $permissions the one permission rule for graph reads
     */
    public function __construct(
        private readonly RealmAccess $access,
        private readonly NoteCapture $capture,
        private readonly GraphWriter $writer,
        private readonly Ontology $ontology,
        private readonly Neo4jConnection $connection,
        private readonly PermissionFilter $permissions,
    ) {
    }

    /**
     * Add a person to the graph of the realm.
     *
     * @param list<string> $aliases other names of the person
     *
     * @throws AuthorizationException when the user may not write in the realm
     */
    public function addPerson(User $user, Realm $realm, string $name, array $aliases = [], ?int $birthYear = null, NoteVisibility $visibility = NoteVisibility::Shared): NoteFact
    {
        $this->assertMayWrite($user, $realm);

        $properties = array_filter(['name' => $name, 'aliases' => $aliases, 'birth_year' => $birthYear], fn (mixed $value) => $value !== [] && $value !== null);
        $node = ['label' => 'Person', 'id' => (string) Str::uuid(), 'properties' => $properties];
        $this->ontology->assertProperties('Person', $properties);

        return $this->store($user, $realm, "{$name} is a person.", $visibility, ['nodes' => [$node], 'edges' => []]);
    }

    /**
     * Add a fact: a relationship between two nodes, each an existing node id or a new node given as `['label' => ..., 'name' => ...]`.
     *
     * @param string|array{label: string, name: string, external_ids?: list<string>} $subject
     * @param string|array{label: string, name: string, external_ids?: list<string>} $object
     *
     * @throws AuthorizationException when the user may not write in the realm
     * @throws UnknownOntologyType when a label or the relationship type is unknown or the ontology does not allow the pair
     * @throws GraphWriteRefused when an existing node is not in the realm, not visible to the user or a Note, or a new end's external ids are malformed
     */
    public function addFact(User $user, Realm $realm, string|array $subject, string $type, string|array $object, NoteVisibility $visibility = NoteVisibility::Shared): NoteFact
    {
        $this->assertMayWrite($user, $realm);

        $from = $this->resolve($user, $realm, $subject);
        $to = $this->resolve($user, $realm, $object);
        $canonical = $this->ontology->assertRelationship($type, $from['label'], $to['label']);

        $payload = [
            'nodes' => array_values(array_map(fn (array $end) => ['label' => $end['label'], 'id' => $end['id'], 'properties' => $end['properties']], array_filter([$from, $to], fn (array $end) => $end['new']))),
            'edges' => [['type' => $canonical, 'from' => $from['id'], 'to' => $to['id']]],
        ];

        return $this->store($user, $realm, "{$from['name']} {$this->phrase($canonical)} {$to['name']}.", $visibility, $payload);
    }

    /**
     * Capture the manual note, keep the fact and write it to the graph in one database transaction, so a refused graph write leaves no note or fact behind.
     *
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, string>>} $payload
     */
    private function store(User $user, Realm $realm, string $text, NoteVisibility $visibility, array $payload): NoteFact
    {
        return DB::transaction(function () use ($user, $realm, $text, $visibility, $payload): NoteFact {
            $note = $this->capture->capture($user, $realm, $text, $visibility, origin: NoteOrigin::Manual)->note;
            $fact = NoteFact::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'payload' => $payload]);

            $this->writer->write(new GraphWrite(
                realmId: $realm->id,
                provenance: new Provenance(authorId: $user->id, visibility: $visibility, sourceNoteId: $note->id),
                nodes: array_map(fn (array $node) => new NodeWrite($node['label'], $node['id'], $node['properties']), $payload['nodes']),
                edges: array_map(fn (array $edge) => new EdgeWrite($edge['type'], $edge['from'], $edge['to']), $payload['edges']),
            ));

            return $fact;
        });
    }

    /**
     * The external ids of a new fact end, each once and in the `source:value` form the matcher and enrichment read.
     *
     * @return list<string>
     *
     * @throws GraphWriteRefused when the ids are not a list of `source:value` strings with a non-empty source and value
     */
    private function externalIds(mixed $externalIds): array
    {
        if (! is_array($externalIds) || ! array_is_list($externalIds)) {
            throw new GraphWriteRefused('The external ids of a fact end must be a list.');
        }

        foreach ($externalIds as $externalId) {
            if (! is_string($externalId) || preg_match('/^[a-z0-9_]+:\S+$/D', $externalId) !== 1) {
                throw new GraphWriteRefused('An external id of a fact end must look like source:value.');
            }
        }

        return array_values(array_unique($externalIds));
    }

    /**
     * Turn one end of a fact into its id, label, name and properties, looking existing nodes up among those the user may see in the realm.
     *
     * @param string|array{label: string, name: string, external_ids?: list<string>} $end
     * @return array{id: string, label: string, name: string, properties: array<string, mixed>, new: bool}
     */
    private function resolve(User $user, Realm $realm, string|array $end): array
    {
        if (is_string($end)) {
            return $this->existing($user, $realm, $end);
        }

        if ($end['label'] === self::NOTE_LABEL) {
            throw new GraphWriteRefused('A fact cannot name a Note node.');
        }

        $this->ontology->assertLabel($end['label']);
        $externalIds = $this->externalIds($end['external_ids'] ?? []);

        return [
            'id' => (string) Str::uuid(),
            'label' => $end['label'],
            'name' => $end['name'],
            'properties' => [
                $this->ontology->namingProperty($end['label']) => $end['name'],
                ...($externalIds === [] ? [] : ['external_ids' => $externalIds]),
            ],
            'new' => true,
        ];
    }

    /**
     * Look up an existing node of the realm by id that the user may see; a Note is never an end of a fact.
     *
     * @return array{id: string, label: string, name: string, properties: array<string, mixed>, new: bool}
     */
    private function existing(User $user, Realm $realm, string $id): array
    {
        $visible = $this->permissions->visibleNode($user, $realm, 'n', Validity::now());
        $rows = $this->connection->client()->run(
            "MATCH (n {id: \$id}) WHERE {$visible->where} RETURN labels(n) AS labels, coalesce(n.name, n.title) AS name",
            [...$visible->parameters, 'id' => $id],
        );

        if ($rows->isEmpty()) {
            throw new GraphWriteRefused("Node {$id} is not a visible node of realm {$realm->id}.");
        }

        $row = $rows->first();
        $label = $row->get('labels')->first();

        if ($label === self::NOTE_LABEL) {
            throw new GraphWriteRefused('A fact cannot name a Note node.');
        }

        return ['id' => $id, 'label' => $label, 'name' => (string) $row->get('name'), 'properties' => [], 'new' => false];
    }

    /**
     * Throw unless the user may write in the realm.
     *
     * @throws AuthorizationException
     */
    private function assertMayWrite(User $user, Realm $realm): void
    {
        if (! $this->access->mayWrite($user, $realm)) {
            throw new AuthorizationException('You may not write in this realm.');
        }
    }

    /**
     * The words that read a relationship type as a sentence part, e.g. PARENT_OF as "is the parent of".
     */
    private function phrase(string $type): string
    {
        $words = strtolower(str_replace('_', ' ', $type));

        if (! str_ends_with($type, '_OF')) {
            return $words;
        }

        return str_starts_with($type, 'PART_') ? "is {$words}" : "is the {$words}";
    }
}
