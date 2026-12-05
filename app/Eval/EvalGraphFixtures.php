<?php

namespace App\Eval;

use App\Enrichment\EnrichmentSettings;
use App\Graph\ManualEntry;
use App\Graph\Neo4jConnection;
use App\Graph\Ontology;
use App\Imports\ImportBatches;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportMapping;
use App\Imports\ImportPresets;
use App\Imports\ProposeImportBatch;
use App\Imports\WriteImportBatch;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * Loads the graph fixtures into a realm: the Discogs-style CSV through the import pipeline, then people, relations and likes through manual entry, then the works from recorded source answers; a second run adds nothing.
 */
class EvalGraphFixtures
{
    public const DIRECTORY = 'evals/fixtures/graph';

    private const CSV = 'discogs.csv';

    private const PRESET = 'discogs-preset.json';

    private const FACTS = 'facts.json';

    public const OWNER_PERSON = 'Me';

    /**
     * @param ImportBatches $batches turns the CSV into a batch
     * @param ImportPresets $presets stores the preset mapping and links it to the batch
     * @param ManualEntry $manual enters people and facts by hand
     * @param Ontology $ontology the only reader of the ontology config
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param RecordedEnrichment $enrichment enriches the works from recorded source answers
     */
    public function __construct(
        private readonly ImportBatches $batches,
        private readonly ImportPresets $presets,
        private readonly ManualEntry $manual,
        private readonly Ontology $ontology,
        private readonly Neo4jConnection $connection,
        private readonly RecordedEnrichment $enrichment,
    ) {
    }

    /**
     * Import the CSV, enter the manual facts and enrich the works from recordings into the realm as the owner, with enrichment read as switched off so no write queues a live job that would send a request.
     *
     * @throws \JsonException when a fixture file is not valid JSON
     * @throws InvalidArgumentException when the import proposes conflicts, which an auto-approved fixture must not have
     */
    public function load(User $owner, Realm $realm): void
    {
        app()->instance(EnrichmentSettings::class, app(EvalEnrichmentSettings::class));

        try {
            $this->importCollection($owner, $realm);
            $this->enterFacts($owner, $realm);
            $this->enrichment->enrich($realm);
        } finally {
            app()->forgetInstance(EnrichmentSettings::class);
        }
    }

    /**
     * The id of the person node that stands for the owner ("Me"), entered by hand when the realm has none yet.
     */
    public function ownerPersonId(User $owner, Realm $realm): string
    {
        return $this->nodeId($realm, 'Person', self::OWNER_PERSON)
            ?? $this->manual->addPerson($owner, $realm, self::OWNER_PERSON)->payload['nodes'][0]['id'];
    }

    /**
     * Upload, propose and write the CSV unless a finished batch of it exists in the realm; the batch is approved without a review because the fixture has no conflicts.
     */
    private function importCollection(User $owner, Realm $realm): void
    {
        $done = ImportBatch::where('realm_id', $realm->id)->where('original_name', self::CSV)->where('status', ImportBatchStatus::Done->value)->exists();

        if ($done) {
            return;
        }

        $preset = $this->readJson(self::PRESET);
        $mapping = ImportMapping::fromArray($preset['mapping']);
        $file = new UploadedFile(base_path(self::DIRECTORY.'/'.self::CSV), self::CSV, 'text/csv', null, true);
        $batch = $this->batches->upload($owner, $realm, $file, NoteVisibility::Shared);

        $this->presets->apply($this->presets->save($owner, $realm, $preset['name'], $mapping), $batch);
        ProposeImportBatch::dispatchSync($batch->id, $mapping->toArray());

        $batch->refresh();

        if (($batch->counts['conflict'] ?? 0) > 0) {
            throw new InvalidArgumentException('The eval collection import proposes conflicts; clear the realm graph and run again.');
        }

        $batch->update(['status' => ImportBatchStatus::Writing, 'processed_rows' => 0]);
        WriteImportBatch::dispatchSync($batch->id);
    }

    /**
     * Enter the people and the facts that are not in the graph yet, reusing nodes by label and name.
     */
    private function enterFacts(User $owner, Realm $realm): void
    {
        $facts = $this->readJson(self::FACTS);

        foreach ($facts['people'] as $person) {
            if ($this->nodeId($realm, 'Person', $person['name']) === null) {
                $this->manual->addPerson($owner, $realm, $person['name']);
            }
        }

        foreach ([...$facts['relations'], ...$facts['likes']] as $fact) {
            $this->enterFact($owner, $realm, $fact);
        }
    }

    /**
     * Enter one fact unless its relationship already exists between two existing nodes.
     *
     * @param array{subject: array{label: string, name: string}, type: string, object: array{label: string, name: string}} $fact
     */
    private function enterFact(User $owner, Realm $realm, array $fact): void
    {
        $from = $this->nodeId($realm, $fact['subject']['label'], $fact['subject']['name']);
        $to = $this->nodeId($realm, $fact['object']['label'], $fact['object']['name']);
        $type = $this->ontology->assertRelationship($fact['type'], $fact['subject']['label'], $fact['object']['label']);

        if ($from !== null && $to !== null && $this->edgeExists($realm, $from, $type, $to)) {
            return;
        }

        $this->manual->addFact($owner, $realm, $from ?? $fact['subject'], $type, $to ?? $fact['object']);
    }

    /**
     * The id of the node of the label with the name in the realm, or null when there is none.
     */
    private function nodeId(Realm $realm, string $label, string $name): ?string
    {
        $this->ontology->assertLabel($label);
        $property = $this->ontology->namingProperty($label);

        $rows = $this->connection->client()->run(
            "MATCH (n:{$label} {realm_id: \$realm}) WHERE n.{$property} = \$name RETURN n.id AS id LIMIT 1",
            ['realm' => $realm->id, 'name' => $name],
        );

        return $rows->isEmpty() ? null : (string) $rows->first()->get('id');
    }

    /**
     * Whether a still valid relationship of the type runs from one node to the other.
     */
    private function edgeExists(Realm $realm, string $from, string $type, string $to): bool
    {
        $rows = $this->connection->client()->run(
            "MATCH (a {id: \$from, realm_id: \$realm})-[r:{$type}]->(b {id: \$to, realm_id: \$realm}) WHERE r.valid_to IS NULL RETURN count(r) AS total",
            ['realm' => $realm->id, 'from' => $from, 'to' => $to],
        );

        return $rows->first()->get('total') > 0;
    }

    /**
     * Decode a fixture file of the graph directory.
     *
     * @return array<string, mixed>
     *
     * @throws \JsonException
     */
    private function readJson(string $file): array
    {
        return json_decode(file_get_contents(base_path(self::DIRECTORY.'/'.$file)), true, flags: JSON_THROW_ON_ERROR);
    }
}
