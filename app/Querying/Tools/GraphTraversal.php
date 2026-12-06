<?php

namespace App\Querying\Tools;

use App\Graph\Neo4jConnection;
use App\Graph\Ontology;
use App\Graph\UnknownOntologyType;
use App\Permissions\CypherCondition;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;
use App\Querying\ToolContext;
use App\Querying\ToolResult;
use Laudis\Neo4j\Types\CypherList;
use Laudis\Neo4j\Types\CypherMap;

/**
 * What the graph tools share: the visible start node, the permission conditions on every edge and node of a path, the
 * relationship types they may follow (never note mentions or cross-realm links) and the shape of nodes and edges they return.
 */
final class GraphTraversal
{
    public const NOT_FOLLOWED = ['MENTIONED_IN', 'SAME_AS'];

    private const NOTE_LABEL = 'Note';

    private const NOT_DESCRIBING = ['aliases', 'external_ids'];

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param Ontology $ontology the only reader of the ontology config
     * @param PermissionFilter $permissions the single rule for what a user may see
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly Ontology $ontology,
        private readonly PermissionFilter $permissions,
    ) {
    }

    /**
     * The entity node with the id when the caller may see it in the realm now, as a node map; null when it is unknown, in another realm or invisible.
     *
     * @return array{id: string, label: string, name: string|null, origin: string, details: array<string, mixed>}|null
     */
    public function visibleNode(ToolContext $context, string $id, Validity $validity): ?array
    {
        $visible = $this->permissions->visibleNode($context->user, $context->realm, 'n', $validity);
        $rows = $this->run(
            "MATCH (n) WHERE n.id = \$id AND NOT n:`Note` AND {$visible->where} RETURN {$this->nodeMap('n')} AS node LIMIT 1",
            [...$visible->parameters, 'id' => $id],
        );

        foreach ($rows as $row) {
            return $row['node'];
        }

        return null;
    }

    /**
     * The same error for an id that is unknown, in another realm or invisible, so a tool never confirms that something exists.
     */
    public function notFound(string $id): ToolResult
    {
        return ToolResult::error(sprintf('Node "%s" not found; use find_entity to look up ids.', $id));
    }

    /**
     * The condition on an edge alias: the permission filter's edge rule at the moment.
     */
    public function edgeCondition(ToolContext $context, string $alias, Validity $validity): CypherCondition
    {
        return $this->permissions->cypher($context->user, $context->realm, $alias, $validity);
    }

    /**
     * The condition on a node alias inside a path: an entity of the realm that holds at the moment; the edges that reach it carry the visibility.
     */
    public function nodeCondition(ToolContext $context, string $alias, Validity $validity): CypherCondition
    {
        $valid = $validity->cypher($alias);

        return new CypherCondition(
            "({$alias}.realm_id = \$permission_realm_id AND NOT {$alias}:`".self::NOTE_LABEL."` AND {$valid->where})",
            [...$valid->parameters, 'permission_realm_id' => $context->realm->id],
        );
    }

    /**
     * The relationship type pattern (such as `:`LIKES`|`OWNS``) for the asked types, synonyms resolved, or every followed type when none are asked.
     *
     * @param list<string>|null $types the types the model asked for
     *
     * @throws UnknownOntologyType when a type is not in the ontology or is one the graph tools never follow
     */
    public function typePattern(?array $types): string
    {
        $followed = array_values(array_diff($this->ontology->relationshipTypes(), self::NOT_FOLLOWED));

        if ($types === null || $types === []) {
            $canonical = $followed;
        } else {
            $canonical = array_values(array_unique(array_map(function (string $type) use ($followed): string {
                $resolved = $this->ontology->canonicalRelationship($type);

                if (! in_array($resolved, $followed, true)) {
                    throw UnknownOntologyType::relationship($type);
                }

                return $resolved;
            }, $types)));
        }

        return ':'.implode('|', array_map(fn (string $type) => '`'.str_replace('`', '``', $type).'`', $canonical));
    }

    /**
     * A Cypher map of a node alias as the tools return it, with its describing properties under details; needs {@see parameters()}.
     */
    public function nodeMap(string $alias): string
    {
        $details = implode(', ', array_map(
            fn (string $property) => "`{$property}`: {$alias}.`{$property}`",
            $this->describingProperties(),
        ));

        return "{id: {$alias}.id, label: [l IN labels({$alias}) WHERE l IN \$traversal_labels][0], name: coalesce({$alias}.name, {$alias}.title), origin: coalesce({$alias}.origin, 'user'), details: {{$details}}}";
    }

    /**
     * The properties of the entity labels that describe a node beyond its name, such as a work's kind and year; aliases and external ids are left out.
     *
     * @return list<string>
     */
    private function describingProperties(): array
    {
        $properties = [];

        foreach (array_diff($this->ontology->labels(), [self::NOTE_LABEL]) as $label) {
            $naming = $this->ontology->namingProperty($label);

            foreach ($this->ontology->properties($label) as $property) {
                if ($property !== $naming && ! in_array($property, self::NOT_DESCRIBING, true)) {
                    $properties[$property] = $property;
                }
            }
        }

        return array_values($properties);
    }

    /**
     * A Cypher map of an edge alias as the tools return and cite it.
     */
    public function edgeMap(string $alias): string
    {
        return "{id: {$alias}.id, type: type({$alias}), from: startNode({$alias}).id, to: endNode({$alias}).id, origin: coalesce({$alias}.origin, 'user'), "
            ."enrichment_source: {$alias}.enrichment_source, external_id: {$alias}.external_id, "
            ."source_note_id: {$alias}.source_note_id, valid_from: toString({$alias}.valid_from), valid_to: toString({$alias}.valid_to)}";
    }

    /**
     * Run a read query and return its rows as plain arrays; the entity labels for {@see nodeMap()} are bound.
     *
     * @param array<string, mixed> $parameters
     *
     * @return list<array<string, mixed>>
     */
    public function run(string $cypher, array $parameters): array
    {
        $labels = array_values(array_diff($this->ontology->labels(), [self::NOTE_LABEL]));
        $rows = [];

        foreach ($this->connection->client()->run($cypher, [...$parameters, 'traversal_labels' => $labels]) as $row) {
            $rows[] = $this->plain($row);
        }

        return $rows;
    }

    /**
     * A node map without its origin, as the model reads it, with the describing properties the node has.
     *
     * @param array{id: string, label: string, name: string|null, origin: string, details?: array<string, mixed>} $node
     *
     * @return array<string, mixed>
     */
    public function shown(array $node): array
    {
        $details = array_filter($node['details'] ?? [], fn (mixed $value) => $value !== null);

        return ['id' => $node['id'], 'label' => $node['label'], 'name' => $node['name'], ...$details];
    }

    /**
     * Turn driver maps and lists into plain arrays.
     */
    private function plain(mixed $value): mixed
    {
        if ($value instanceof CypherMap || $value instanceof CypherList) {
            $value = $value->toArray();
        }

        return is_array($value) ? array_map($this->plain(...), $value) : $value;
    }
}
