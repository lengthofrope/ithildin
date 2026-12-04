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
     * The Neo4j client of the test graph.
     */
    protected function graph(): \Laudis\Neo4j\Contracts\ClientInterface
    {
        return $this->app->make(Neo4jConnection::class)->client();
    }
}
