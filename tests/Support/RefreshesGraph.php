<?php

namespace Tests\Support;

use App\Graph\Neo4jConnection;

/**
 * Empties the throwaway Neo4j test graph before each test that uses it.
 */
trait RefreshesGraph
{
    /**
     * Delete every node and relationship from the test graph.
     */
    protected function setUpRefreshesGraph(): void
    {
        $this->graph()->run('MATCH (n) DETACH DELETE n');
    }

    /**
     * Drop the constraints and indexes a test applied, so no schema leaks into tests that expect an empty graph.
     * Skipped silently when the connection was pointed at an unreachable server.
     */
    protected function tearDownRefreshesGraph(): void
    {
        try {
            $client = $this->graph();

            foreach ($client->run('SHOW CONSTRAINTS YIELD name') as $row) {
                $client->run('DROP CONSTRAINT `'.$row->get('name').'`');
            }

            foreach ($client->run("SHOW INDEXES YIELD name, type WHERE type <> 'LOOKUP'") as $row) {
                $client->run('DROP INDEX `'.$row->get('name').'`');
            }
        } catch (\RuntimeException) {
            return;
        }
    }

    /**
     * Give every node without edges a shared, open mention in its own realm, so a node seeded by hand is visible to the
     * members of its realm the way a node written from a shared note is.
     */
    protected function mentionBareNodes(): void
    {
        $this->graph()->run(
            "MATCH (n) WHERE NOT n:Note AND NOT (n)--()
            CREATE (n)-[:MENTIONED_IN {realm_id: n.realm_id, visibility: 'shared', author_id: 0, valid_from: datetime('2000-01-01T00:00:00Z')}]->(:Note {id: 'seed-note-' + n.id, realm_id: n.realm_id})",
        );
    }

    /**
     * The Neo4j client of the test graph.
     */
    protected function graph(): \Laudis\Neo4j\Contracts\ClientInterface
    {
        return $this->app->make(Neo4jConnection::class)->client();
    }
}
