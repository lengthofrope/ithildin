<?php

namespace App\Imports;

use App\Graph\Ontology;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use Ramsey\Uuid\Uuid;

/**
 * Turns the rows of a batch into deterministic proposals of nodes and edges from the mapping, matched to the realm's existing nodes.
 */
class ImportProposer
{
    private const NAMESPACE = '6f1c8a52-4d3e-5b7a-9c0d-2e8f41a6b937';

    private const ALIAS_SEPARATOR = ';';

    private const EXTERNAL_ID_SEPARATOR = '|';

    /**
     * Proposed nodes of the current run, keyed by label and identity.
     *
     * @var array<string, array{key: string, label: string, id: string, properties: array<string, mixed>, match: string, candidates: list<array<string, mixed>>, check: bool}>
     */
    private array $entities = [];

    /**
     * Rows of the current run per row status.
     *
     * @var array<string, int>
     */
    private array $rowCounts = [];

    /**
     * Ids of the rows already imported or proposed earlier, keyed by "external:{id}" or "hash:{row hash}".
     *
     * @var array<string, int>
     */
    private array $imported = [];

    /**
     * The batch's entities with external ids per "Label|normalised name", keyed by their identity, each with its sorted external ids and its first seen name and aliases.
     *
     * @var array<string, array<string, array{external_ids: array<string, string>, name: string, aliases: list<string>}>>
     */
    private array $inBatch = [];

    /**
     * @param EntityMatcher $matcher matches entities to the realm's nodes
     * @param NameNormaliser $normaliser the form names are compared in
     * @param Ontology $ontology the only reader of the ontology config
     * @param FixedNodes $fixedNodes checks the fixed nodes picked by id
     * @param DiscogsNames $discogsNames cleans the names of labels with a Discogs id column
     * @param int $chunkSize rows read and counted as processed per step
     */
    public function __construct(
        private readonly EntityMatcher $matcher,
        private readonly NameNormaliser $normaliser,
        private readonly Ontology $ontology,
        private readonly FixedNodes $fixedNodes,
        private readonly DiscogsNames $discogsNames,
        private readonly int $chunkSize = 100,
    ) {
    }

    /**
     * The deterministic id of a proposed node: uuid v5 of realm, label and normalised identity.
     */
    public static function nodeId(int $realmId, string $label, string $identity): string
    {
        return Uuid::uuid5(self::NAMESPACE, $realmId.'|'.$label.'|'.$identity)->toString();
    }

    /**
     * Propose every row of the batch, updating its processed rows as it goes, and store and return the summary.
     */
    public function propose(ImportBatch $batch, ImportMapping $mapping): ImportSummary
    {
        $this->entities = [];
        $this->rowCounts = [];
        $this->imported = [];
        $this->matcher->forget();
        $this->indexInBatch($batch, $mapping);
        $processed = 0;

        $batch->update(['processed_rows' => 0]);

        $batch->rows()->orderBy('row_number')->chunk($this->chunkSize, function ($rows) use ($batch, $mapping, &$processed): void {
            $this->loadImported($batch, $rows->all(), $mapping);

            foreach ($rows as $row) {
                $this->proposeRow($row, $batch, $mapping);
            }

            $processed += $rows->count();
            $batch->update(['processed_rows' => $processed]);
        });

        $summary = $this->summary();
        $batch->update(['counts' => $summary->toArray()]);

        return $summary;
    }

    /**
     * Index every entity of the batch that has external ids by label and normalised name, reading the rows in chunks.
     */
    private function indexInBatch(ImportBatch $batch, ImportMapping $mapping): void
    {
        $this->inBatch = [];

        $batch->rows()->orderBy('row_number')->select(['id', 'row_number', 'data'])->chunk($this->chunkSize, function ($rows) use ($mapping): void {
            foreach ($rows as $row) {
                [$properties, $externalIds] = $this->readRow($row->data, $mapping);

                foreach ($externalIds as $label => $ids) {
                    $name = (string) ($properties[$label][$this->ontology->namingProperty($label)] ?? '');

                    if ($name === '') {
                        continue;
                    }

                    ksort($ids);
                    $this->inBatch[$label.'|'.$this->normaliser->normalise($name)][$this->matcher->externalKeys($ids)[0]] ??= [
                        'external_ids' => $ids,
                        'name' => $name,
                        'aliases' => $properties[$label]['aliases'] ?? [],
                    ];
                }
            }
        });

        foreach ($this->inBatch as $name => $entities) {
            ksort($entities);
            $this->inBatch[$name] = $entities;
        }
    }

    /**
     * Build and store the proposal of one row.
     */
    private function proposeRow(ImportRow $row, ImportBatch $batch, ImportMapping $mapping): void
    {
        [$properties, $externalIds] = $this->readRow($row->data, $mapping);
        $externalId = $this->rowExternalId($row->data, $mapping);
        $missing = $this->missingIdentifyingColumn($properties, $mapping);

        if ($missing !== null) {
            $this->store($row, ImportRowStatus::Skipped, ['reason' => "Column {$missing} is empty."], $externalId);

            return;
        }

        $identity = $this->rowIdentity($row, $externalId);

        if (isset($this->imported[$identity])) {
            $this->store($row, ImportRowStatus::Duplicate, ['duplicate_of' => $this->imported[$identity]], $externalId);

            return;
        }

        $this->imported[$identity] = $row->id;
        $nodes = [];

        foreach ($mapping->labels() as $label) {
            $name = (string) ($properties[$label][$this->ontology->namingProperty($label)] ?? '');
            $nodes[$label] = $this->entity($batch, $mapping, $label, $name, $externalIds[$label] ?? [], $properties[$label] ?? []);
        }

        $proposed = array_values($nodes);
        $edges = [];

        foreach ($mapping->edges() as $edge) {
            $edges[] = ['type' => $edge['type'], 'from' => $nodes[$edge['from']]['id'], 'to' => $nodes[$edge['to']]['id']];
        }

        foreach ($mapping->constants() as $constant) {
            $ends = [];

            foreach (['from', 'to'] as $end) {
                if (is_string($constant[$end])) {
                    $ends[$end] = $nodes[$constant[$end]];

                    continue;
                }

                $fixed = $constant[$end];
                $ends[$end] = isset($fixed['id'])
                    ? $this->pickedEntity($batch, $fixed['label'], $fixed['id'])
                    : $this->entity($batch, $mapping, $fixed['label'], $fixed['name'], [], [$this->ontology->namingProperty($fixed['label']) => $fixed['name']]);
                $proposed[] = $ends[$end];
            }

            $edges[] = ['type' => $constant['type'], 'from' => $ends['from']['id'], 'to' => $ends['to']['id']];
        }

        $owner = ImportBatchOwner::fromBatch($batch);

        if ($owner !== null) {
            if (! isset($nodes[$owner->label])) {
                throw new InvalidImportMapping("Whose data is this? points to {$owner->label}, which the mapping does not read.");
            }

            $person = $this->pickedEntity($batch, ImportBatchOwner::PERSON, $owner->nodeId);
            $proposed[] = $person;
            $edges[] = ['type' => $owner->relation, 'from' => $person['id'], 'to' => $nodes[$owner->label]['id']];
        }

        $this->store($row, ImportRowStatus::Proposed, ['nodes' => $this->uniqueNodes($proposed), 'edges' => $edges], $externalId);
    }

    /**
     * Remember the approved, not undone rows of other batches of the realm that share an external id or row hash with the chunk.
     *
     * @param list<ImportRow> $rows
     */
    private function loadImported(ImportBatch $batch, array $rows, ImportMapping $mapping): void
    {
        $externalIds = array_values(array_filter(array_map(fn (ImportRow $row) => $this->rowExternalId($row->data, $mapping), $rows)));
        $hashes = array_map(fn (ImportRow $row) => $row->row_hash, $rows);

        $approved = ImportRow::query()
            ->where('realm_id', $batch->realm_id)
            ->where('import_batch_id', '!=', $batch->id)
            ->where('status', ImportRowStatus::Written->value)
            ->where(fn ($query) => $query->whereIn('external_id', $externalIds)->orWhereIn('row_hash', $hashes))
            ->orderBy('id')
            ->get(['id', 'external_id', 'row_hash']);

        foreach ($approved as $row) {
            if ($row->external_id !== null) {
                $this->imported['external:'.$row->external_id] ??= $row->id;
            }

            $this->imported['hash:'.$row->row_hash] ??= $row->id;
        }
    }

    /**
     * What makes a row the same as an earlier one: its external id, or else its row hash.
     */
    private function rowIdentity(ImportRow $row, ?string $externalId): string
    {
        return $externalId !== null ? 'external:'.$externalId : 'hash:'.$row->row_hash;
    }

    /**
     * The first column mapped to a label's naming property that is empty in the row, described as "Column (Label.property)", or null.
     *
     * @param array<string, array<string, mixed>> $properties
     */
    private function missingIdentifyingColumn(array $properties, ImportMapping $mapping): ?string
    {
        foreach ($mapping->targets() as $column => $target) {
            $naming = $this->ontology->namingProperty($target['label']);

            if ($target['source'] === null && $target['property'] === $naming && ! isset($properties[$target['label']][$naming])) {
                return "{$column} ({$target['label']}.{$naming})";
            }
        }

        return null;
    }

    /**
     * Read the mapped values of a row per label: ontology properties and external ids, leaving out empty cells.
     *
     * @param array<string, string> $data
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, string>>}
     */
    private function readRow(array $data, ImportMapping $mapping): array
    {
        $properties = [];
        $externalIds = [];

        foreach ($mapping->targets() as $column => $target) {
            $value = trim((string) ($data[$column] ?? ''));

            if ($value === '') {
                continue;
            }

            if ($target['source'] !== null) {
                $externalIds[$target['label']][$target['source']] = $value;
            } elseif ($target['property'] === 'aliases') {
                $properties[$target['label']]['aliases'] = array_values(array_filter(array_map('trim', explode(self::ALIAS_SEPARATOR, $value)), 'strlen'));
            } elseif ($target['property'] === $this->ontology->namingProperty($target['label'])) {
                $properties[$target['label']][$target['property']] = $this->discogsNames->clean($value, $target['label'], $mapping);
            } else {
                $properties[$target['label']][$target['property']] = $value;
            }
        }

        return [$properties, $externalIds];
    }

    /**
     * Return the proposed node of an entity, matching it the first time it appears in the batch.
     *
     * @param array<string, string> $externalIds
     * @param array<string, mixed> $properties
     * @return array{key: string, label: string, id: string, properties: array<string, mixed>, match: string, candidates: list<array<string, mixed>>, check: bool}
     */
    private function entity(ImportBatch $batch, ImportMapping $mapping, string $label, string $name, array $externalIds, array $properties): array
    {
        $joinable = $externalIds === [] ? ($this->inBatch[$label.'|'.$this->normaliser->normalise($name)] ?? []) : [];

        if (count($joinable) > 1) {
            return $this->inBatchConflict($batch, $label, $name, $properties, $joinable);
        }

        if ($joinable !== []) {
            $externalIds = reset($joinable)['external_ids'];
        }

        ksort($externalIds);
        $keys = $this->matcher->externalKeys($externalIds);
        $identity = $keys[0] ?? 'name:'.$this->normaliser->normalise($name);
        $key = $label.'|'.$identity;

        if (isset($this->entities[$key])) {
            return $this->entities[$key];
        }

        $match = $this->matcher->match($batch->uploader, $batch->realm, $label, $name, $externalIds);

        if ($match->status === MatchStatus::Matched) {
            $keys = array_values(array_unique([...$match->candidates[0]['external_ids'], ...$keys]));
        }

        if ($keys !== []) {
            $properties['external_ids'] = $keys;
        }

        return $this->entities[$key] = [
            'key' => $key,
            'label' => $label,
            'id' => $match->id() ?? self::nodeId($batch->realm_id, $label, $identity),
            'properties' => $properties,
            'match' => $match->status->value,
            'candidates' => $match->candidates,
            'check' => $match->status === MatchStatus::New && in_array($label, $mapping->checkLabels(), true),
        ];
    }

    /**
     * Return the proposed node of a fixed node picked by id: that node itself, written create-only so a rebuild recreates it from its snapshot when needed.
     *
     * @return array{key: string, label: string, id: string, properties: array<string, mixed>, match: string, candidates: list<array<string, mixed>>, check: bool, create_only: bool}
     *
     * @throws InvalidImportMapping when the node is not a visible node of that label in the batch's realm
     */
    private function pickedEntity(ImportBatch $batch, string $label, string $id): array
    {
        $key = $label.'|id:'.$id;

        return $this->entities[$key] ??= [
            'key' => $key,
            'label' => $label,
            'id' => $id,
            'properties' => [$this->ontology->namingProperty($label) => $this->fixedNodes->name($batch, $label, $id)],
            'match' => MatchStatus::Matched->value,
            'candidates' => [],
            'check' => false,
            'create_only' => true,
        ];
    }

    /**
     * Return the proposed node of a name-only entity that two or more in-batch entities with external ids share its name with:
     * a conflict with its name identity, listing those entities as candidates.
     *
     * @param array<string, mixed> $properties
     * @param array<string, array{external_ids: array<string, string>, name: string, aliases: list<string>}> $joinable
     * @return array{key: string, label: string, id: string, properties: array<string, mixed>, match: string, candidates: list<array<string, mixed>>, check: bool}
     */
    private function inBatchConflict(ImportBatch $batch, string $label, string $name, array $properties, array $joinable): array
    {
        $identity = 'name:'.$this->normaliser->normalise($name);
        $key = $label.'|'.$identity;

        if (isset($this->entities[$key])) {
            return $this->entities[$key];
        }

        $candidates = [];

        foreach ($joinable as $externalIdentity => $entity) {
            $match = $this->matcher->match($batch->uploader, $batch->realm, $label, $entity['name'], $entity['external_ids']);
            $candidates[] = [
                'id' => $match->id() ?? self::nodeId($batch->realm_id, $label, $externalIdentity),
                'name' => $entity['name'],
                'aliases' => $entity['aliases'],
                'external_ids' => $this->matcher->externalKeys($entity['external_ids']),
                'in_batch' => true,
            ];
        }

        return $this->entities[$key] = [
            'key' => $key,
            'label' => $label,
            'id' => self::nodeId($batch->realm_id, $label, $identity),
            'properties' => $properties,
            'match' => MatchStatus::Conflict->value,
            'candidates' => $candidates,
            'check' => false,
        ];
    }

    /**
     * The row's own external id: every mapped external id column with a value as "source:value", joined in column order,
     * so rows that only share the external id of one of their entities are not the same row.
     *
     * @param array<string, string> $data
     */
    private function rowExternalId(array $data, ImportMapping $mapping): ?string
    {
        $keys = [];

        foreach ($mapping->targets() as $column => $target) {
            $value = trim((string) ($data[$column] ?? ''));

            if ($target['source'] !== null && $value !== '') {
                $keys[] = $target['source'].':'.$value;
            }
        }

        return $keys === [] ? null : implode(self::EXTERNAL_ID_SEPARATOR, $keys);
    }

    /**
     * Drop nodes proposed twice in one row, keeping the first.
     *
     * @param list<array{id: string}> $nodes
     * @return list<array{id: string}>
     */
    private function uniqueNodes(array $nodes): array
    {
        $unique = [];

        foreach ($nodes as $node) {
            $unique[$node['id']] ??= $node;
        }

        return array_values($unique);
    }

    /**
     * Store the row's outcome and count it.
     *
     * @param array<string, mixed> $proposal
     */
    private function store(ImportRow $row, ImportRowStatus $status, array $proposal, ?string $externalId): void
    {
        $row->update(['status' => $status, 'proposal' => $proposal, 'external_id' => $externalId, 'decision' => null]);
        $this->rowCounts[$status->value] = ($this->rowCounts[$status->value] ?? 0) + 1;
    }

    /**
     * Count the distinct proposed items per match status and the duplicate and skipped rows.
     */
    private function summary(): ImportSummary
    {
        $matches = array_count_values(array_column($this->entities, 'match'));

        return new ImportSummary(
            new: $matches[MatchStatus::New->value] ?? 0,
            matched: $matches[MatchStatus::Matched->value] ?? 0,
            conflict: $matches[MatchStatus::Conflict->value] ?? 0,
            duplicate: $this->rowCounts[ImportRowStatus::Duplicate->value] ?? 0,
            skipped: $this->rowCounts[ImportRowStatus::Skipped->value] ?? 0,
        );
    }
}
