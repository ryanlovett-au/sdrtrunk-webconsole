<?php

namespace App\Relay;

use Clue\React\Redis\Client;
use React\Promise\PromiseInterface;

/**
 * Redeems the tickets that {@see ConsoleTickets} issued.
 */
class RedisTicketRedeemer implements TicketRedeemer
{
    public function __construct(private readonly Client $redis, private readonly string $prefix) {}

    public function redeem(string $ticket): PromiseInterface
    {
        // Read and removed in one step, so a ticket can't be used twice
        return $this->redis->__call('getdel', [$this->prefix.ConsoleTickets::key($ticket)])
            ->then(fn (?string $userId): ?int => $userId === null ? null : (int) $userId);
    }
}
