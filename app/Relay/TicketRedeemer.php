<?php

namespace App\Relay;

use React\Promise\PromiseInterface;

interface TicketRedeemer
{
    /**
     * Uses up a ticket. Must not block the event loop.
     *
     * @return PromiseInterface<string|null> the grant of {@see ConsoleAccess} it was issued for, or null when it isn't valid
     */
    public function redeem(string $ticket): PromiseInterface;
}
