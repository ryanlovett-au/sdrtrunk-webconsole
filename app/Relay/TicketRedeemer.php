<?php

namespace App\Relay;

use React\Promise\PromiseInterface;

interface TicketRedeemer
{
    /**
     * Uses up a ticket. Must not block the event loop.
     *
     * @return PromiseInterface<int|null> the id of the user it was issued to, or null when it isn't valid
     */
    public function redeem(string $ticket): PromiseInterface;
}
