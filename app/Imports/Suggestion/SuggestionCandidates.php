<?php

namespace App\Imports\Suggestion;

use App\Enrichment\EnrichmentSource;
use App\Extraction\ExtractableTypes;
use App\Graph\Neo4jConnection;
use App\Imports\EntityMatcher;
use App\Imports\MatchStatus;
use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;
use App\Realms\PersonLinks;

/**
 * The existing graph nodes a mapping suggestion may reuse, read as the uploader: their linked person, the realm's collections and the nodes sample values match; nothing the uploader may not see.
 */
class SuggestionCandidates
{
    public const MAX_COLLECTIONS = 20;

    public const MAX_LOOKUPS = 40;

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param PermissionFilter $permissions the one permission rule for graph reads
     * @param EntityMatcher $matcher matches sample values to the visible nodes of a label
     * @param PersonLinks $personLinks which person node describes the uploader
     * @param ExtractableTypes $types the entity labels sample values are matched against
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly PermissionFilter $permissions,
        private readonly EntityMatcher $matcher,
        private readonly PersonLinks $personLinks,
        private readonly ExtractableTypes $types,
    ) {
    }

    /**
     * The candidates for the user in the realm: the linked person when visible, at most 20 visible collections by name, and per distinct sample value (at most 40 lookups) the visible nodes it matches.
     *
     * @return array{person: array{id: string, label: string, name: string}|null, collections: list<array{id: string, label: string, name: string}>, matches: list<array{value: string, column: string, id: string, label: string, name: string}>}
     */
    public function for(User $user, Realm $realm, SuggestionSample $sample): array
    {
        $this->matcher->forget();

        return [
            'person' => $this->person($user, $realm),
            'collections' => $this->collections($user, $realm),
            'matches' => $this->matches($user, $realm, $sample),
        ];
    }

    /**
     * The person node linked to the user in the realm, or null when there is no link or the user may not see the node.
     *
     * @return array{id: string, label: string, name: string}|null
     */
    private function person(User $user, Realm $realm): ?array
    {
        $id = $this->personLinks->personOf($user, $realm);

        if ($id === null) {
            return null;
        }

        return $this->visibleNodes($user, $realm, 'Person', 'name', 'n.id = $candidateId', ['candidateId' => $id], 1)[0] ?? null;
    }

    /**
     * The first 20 visible collections of the realm, ordered by name.
     *
     * @return list<array{id: string, label: string, name: string}>
     */
    private function collections(User $user, Realm $realm): array
    {
        return $this->visibleNodes($user, $realm, 'Collection', 'name', 'true', [], self::MAX_COLLECTIONS);
    }

    /**
     * The visible nodes of the label that pass the extra condition, ordered by name, as candidate maps.
     *
     * @param array<string, mixed> $parameters the parameters of the extra condition
     * @return list<array{id: string, label: string, name: string}>
     */
    private function visibleNodes(User $user, Realm $realm, string $label, string $naming, string $condition, array $parameters, int $limit): array
    {
        $visible = $this->permissions->visibleNode($user, $realm, 'n', Validity::now());
        $rows = $this->connection->client()->run(
            "MATCH (n:`{$label}`) WHERE {$condition} AND {$visible->where} RETURN n.id AS id, n.`{$naming}` AS name ORDER BY name, id LIMIT \$candidateLimit",
            [...$visible->parameters, ...$parameters, 'candidateLimit' => $limit],
        );

        $nodes = [];

        foreach ($rows as $row) {
            $nodes[] = ['id' => (string) $row->get('id'), 'label' => $label, 'name' => (string) $row->get('name')];
        }

        return $nodes;
    }

    /**
     * Per distinct value of each column, column by column and at most 40 values in all, the visible nodes it matches by name, alias or external id.
     *
     * @return list<array{value: string, column: string, id: string, label: string, name: string}>
     */
    private function matches(User $user, Realm $realm, SuggestionSample $sample): array
    {
        $matches = [];

        foreach (array_slice($this->lookups($sample), 0, self::MAX_LOOKUPS) as [$column, $value]) {
            foreach ($this->types->labels() as $label) {
                $candidate = $this->matchedCandidate($user, $realm, $label, $value);

                if ($candidate !== null) {
                    $matches[] = ['value' => $value, 'column' => $column, 'id' => $candidate['id'], 'label' => $label, 'name' => $candidate['name']];
                }
            }
        }

        return $matches;
    }

    /**
     * The distinct non-empty values of each column, column by column in header order, as [column, value] pairs.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function lookups(SuggestionSample $sample): array
    {
        $lookups = [];

        foreach ($sample->headers as $column) {
            $values = array_unique(array_filter(
                array_map(fn (array $row): string => trim($row[$column] ?? ''), $sample->rows),
                fn (string $value): bool => $value !== '',
            ));

            foreach ($values as $value) {
                $lookups[] = [$column, $value];
            }
        }

        return $lookups;
    }

    /**
     * The one visible node of the label the value names, or carries as an external id of a source whose id pattern it fits; null when none or several fit.
     *
     * @return array{id: string, name: string}|null
     */
    private function matchedCandidate(User $user, Realm $realm, string $label, string $value): ?array
    {
        $byName = $this->matcher->match($user, $realm, $label, $value, []);

        if ($byName->status === MatchStatus::Matched) {
            return $byName->candidates[0];
        }

        foreach (EnrichmentSource::cases() as $source) {
            if (preg_match($source->idPattern(), $value) !== 1) {
                continue;
            }

            $byExternalId = $this->matcher->match($user, $realm, $label, $value, [$source->value => $value]);

            if ($byExternalId->status === MatchStatus::Matched) {
                return $byExternalId->candidates[0];
            }
        }

        return null;
    }
}
