<?php

namespace App\Health;

use App\Graph\Neo4jConnection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Redis\RedisManager;
use RuntimeException;

/**
 * Fails the /up health check unless PostgreSQL, Redis and Neo4j answer.
 */
final class ServiceHealthCheck
{
    /**
     * @param DatabaseManager $database The relational database connections.
     * @param RedisManager $redis The Redis connections.
     * @param Neo4jConnection $neo4j The graph database connection.
     */
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly RedisManager $redis,
        private readonly Neo4jConnection $neo4j,
    ) {
    }

    /**
     * Checks every service and throws on the first that does not answer.
     *
     * @throws RuntimeException When a service is unavailable.
     */
    public function handle(DiagnosingHealth $event): void
    {
        $this->database->connection()->select('select 1');
        $this->redis->connection()->ping();

        if (! $this->neo4j->ping()) {
            throw new RuntimeException('Neo4j is unavailable.');
        }
    }
}
