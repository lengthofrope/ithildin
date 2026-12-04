<?php

namespace App\Graph;

use Laudis\Neo4j\Authentication\Authenticate;
use Laudis\Neo4j\ClientBuilder;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Databags\DriverConfiguration;
use Throwable;

/**
 * The single Neo4j client binding of the app, configured from config/ithildin.php.
 */
final class Neo4jConnection
{
    private ?ClientInterface $client = null;

    /**
     * @param string $uri Bolt URI of the Neo4j server.
     * @param string $username Neo4j user name.
     * @param string $password Neo4j password.
     * @param float $timeout Seconds to wait for a connection.
     */
    public function __construct(
        private readonly string $uri,
        private readonly string $username,
        private readonly string $password,
        private readonly float $timeout,
    ) {
    }

    /**
     * Returns the client, building it on first use.
     */
    public function client(): ClientInterface
    {
        return $this->client ??= ClientBuilder::create()
            ->withDriver('default', $this->uri, Authenticate::basic($this->username, $this->password))
            ->withDefaultDriver('default')
            ->withDefaultDriverConfiguration(
                DriverConfiguration::default()->withAcquireConnectionTimeout($this->timeout),
            )
            ->build();
    }

    /**
     * Tells whether the server answers a trivial query.
     */
    public function ping(): bool
    {
        try {
            return $this->client()->run('RETURN 1 AS ok')->first()->get('ok') === 1;
        } catch (Throwable) {
            return false;
        }
    }
}
