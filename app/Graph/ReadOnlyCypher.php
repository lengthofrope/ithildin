<?php

namespace App\Graph;

use Laudis\Neo4j\Databags\Plan;
use Laudis\Neo4j\Databags\SessionConfiguration;
use Laudis\Neo4j\Enum\AccessMode;
use Laudis\Neo4j\Types\CypherList;
use Laudis\Neo4j\Types\CypherMap;
use Laudis\Neo4j\Types\Node;
use Laudis\Neo4j\Types\Relationship;
use Throwable;

/**
 * Runs Cypher read-only: an EXPLAIN plan gate on procedures and LOAD CSV, then a READ session transaction that is always rolled back (ADR-013).
 */
final class ReadOnlyCypher
{
    private const ALLOWED_PROCEDURES = [
        'db.labels',
        'db.relationshipTypes',
        'db.propertyKeys',
        'db.schema.visualization',
        'db.index.fulltext.queryNodes',
        'db.index.vector.queryNodes',
    ];

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     */
    public function __construct(private readonly Neo4jConnection $connection)
    {
    }

    /**
     * Run a read query and return at most $limit rows; the query never commits.
     *
     * @param string $cypher the query to run
     * @param int $limit the most rows to return
     *
     * @throws CypherRefused when the query writes, calls a procedure off the allow-list, or is invalid
     */
    public function run(string $cypher, int $limit = 200): CypherResult
    {
        try {
            $this->assertPlanIsReadOnly($cypher);

            return $this->runRolledBack($cypher, $limit);
        } catch (CypherRefused $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new CypherRefused($e->getMessage(), 0, $e);
        }
    }

    /**
     * Refuse plans that call a procedure off the allow-list or read an outside file.
     */
    private function assertPlanIsReadOnly(string $cypher): void
    {
        $plan = $this->connection->client()->run('EXPLAIN '.$cypher)->getSummary()->getPlan();

        if ($plan !== null) {
            $this->assertOperatorsAllowed($plan);
        }
    }

    /**
     * Walk the plan tree and refuse forbidden operators.
     */
    private function assertOperatorsAllowed(Plan $plan): void
    {
        $operator = explode('@', $plan->getOperator())[0];

        if ($operator === 'LoadCSV') {
            throw new CypherRefused('LOAD CSV is not allowed in the console.');
        }

        if ($operator === 'ProcedureCall') {
            $details = (string) ($plan->getArgs()->toArray()['details'] ?? '');
            $name = strstr($details, '(', true) ?: $details;

            if (! in_array($name, self::ALLOWED_PROCEDURES, true)) {
                throw new CypherRefused(sprintf('The procedure "%s" is not allowed in the console.', $name));
            }
        }

        foreach ($plan->getChildren() as $child) {
            $this->assertOperatorsAllowed($child);
        }
    }

    /**
     * Run the query in a READ session transaction, refuse it when any counter shows a change, and always roll back.
     */
    private function runRolledBack(string $cypher, int $limit): CypherResult
    {
        $session = $this->connection->client()->getDriver('default')->createSession(
            SessionConfiguration::default()->withAccessMode(AccessMode::READ()),
        );
        $tx = $session->beginTransaction();

        try {
            $result = $tx->run($cypher);
            $columns = [];
            $rows = [];
            $truncated = false;

            foreach ($result as $record) {
                if (count($rows) >= $limit) {
                    $truncated = true;

                    continue;
                }

                $columns = $record->keys()->toArray();
                $rows[] = array_map(fn (string $key) => $this->plain($record->get($key)), $columns);
            }

            $stats = $result->getSummary()->getCounters();

            if ($stats->containsUpdates() || $stats->containsSystemUpdates()) {
                throw new CypherRefused('The console only runs read queries; this query would change data.');
            }

            return new CypherResult($columns, $rows, $truncated);
        } finally {
            $tx->rollback();
        }
    }

    /**
     * Turn a driver value into plain PHP data a view can print.
     */
    private function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Node => ['labels' => $value->getLabels()->toArray(), 'properties' => $this->plain($value->getProperties())],
            $value instanceof Relationship => ['type' => $value->getType(), 'properties' => $this->plain($value->getProperties())],
            $value instanceof CypherMap, $value instanceof CypherList => array_map($this->plain(...), $value->toArray()),
            is_array($value) => array_map($this->plain(...), $value),
            is_object($value) && method_exists($value, 'toArray') => $this->plain($value->toArray()),
            is_object($value) && method_exists($value, '__toString') => (string) $value,
            default => $value,
        };
    }
}
