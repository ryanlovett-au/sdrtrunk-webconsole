<?php

namespace App\Sdrtrunk;

use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\ConnectorInterface;

/**
 * Opens connections that can't end the relay, see {@see GuardedConnection}.
 */
readonly class GuardedConnector implements ConnectorInterface
{
    public function __construct(private ConnectorInterface $connector) {}

    /**
     * @param  string  $uri
     * @return PromiseInterface<ConnectionInterface>
     */
    public function connect($uri): PromiseInterface
    {
        return $this->connector->connect($uri)->then(fn (ConnectionInterface $connection): ConnectionInterface => new GuardedConnection($connection));
    }
}
