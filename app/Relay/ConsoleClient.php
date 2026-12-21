<?php

namespace App\Relay;

use Ratchet\RFC6455\Messaging\Frame;
use React\Socket\ConnectionInterface;

/**
 * One operator's browser that is connected to the relay and signed in.
 */
class ConsoleClient
{
    /** @var array<string, bool> whether to send audio, by the talkgroup id of each card */
    public array $talkgroups = [];

    /** Whether to send the calls of every talkgroup, rather than only those on the layout */
    public bool $allCalls = false;

    /** @var array<int, true> ids of the active calls the browser was told about */
    public array $knownCalls = [];

    /** False until the browser has said what it wants to receive */
    public bool $subscribed = false;

    private ?float $blockedSince = null;

    public function __construct(public readonly int $userId, private readonly ConnectionInterface $connection)
    {
        $connection->on('drain', fn () => $this->blockedSince = null);
    }

    /**
     * @param  string  $json  an encoded message, so that one meant for many browsers is encoded once
     */
    public function send(string $json): void
    {
        $this->write(new Frame($json, true, Frame::OP_TEXT));
    }

    public function ping(): void
    {
        $this->write(new Frame('', true, Frame::OP_PING));
    }

    public function close(int $code, string $reason): void
    {
        $this->connection->end((new Frame(pack('n', $code).$reason, true, Frame::OP_CLOSE))->getContents());
    }

    /**
     * Drops the connection without waiting for the browser to take what was already sent.
     */
    public function abort(): void
    {
        $this->connection->close();
    }

    /**
     * How long the browser has not kept up, in seconds.
     */
    public function blockedFor(): float
    {
        return $this->blockedSince === null ? 0 : hrtime(true) / 1e9 - $this->blockedSince;
    }

    /**
     * @param  list<string>  $talkgroupIds
     */
    public function wants(array $talkgroupIds): bool
    {
        if (! $this->subscribed) {
            return false;
        }

        if ($this->allCalls) {
            return true;
        }

        foreach ($talkgroupIds as $id) {
            if (isset($this->talkgroups[$id])) {
                return true;
            }
        }

        return false;
    }

    private function write(Frame $frame): void
    {
        // False means the data was accepted but the connection is falling behind
        if ($this->connection->write($frame->getContents()) === false) {
            $this->blockedSince ??= hrtime(true) / 1e9;
        }
    }
}
