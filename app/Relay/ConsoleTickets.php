<?php

namespace App\Relay;

use App\Models\User;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * One-time tickets that a signed-in browser opens its connection to the relay with.
 *
 * Browsers can't send headers when they open a WebSocket, and a ticket in the address would end up in logs, so the
 * ticket is the first message on the connection.
 */
class ConsoleTickets
{
    private const int LIFETIME = 30;

    public function issue(User $user): string
    {
        $ticket = Str::random(48);

        Redis::setex(self::key($ticket), self::LIFETIME, ConsoleAccess::grant($user));

        return $ticket;
    }

    /**
     * Where a ticket's grant is kept, before Laravel's Redis prefix. Only a hash of the ticket is stored.
     */
    public static function key(string $ticket): string
    {
        return 'console_ticket:'.hash('sha256', $ticket);
    }
}
