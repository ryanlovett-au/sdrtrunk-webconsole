<?php

namespace App\Sdrtrunk;

use Evenement\EventEmitterTrait;
use React\Socket\ConnectionInterface;
use React\Stream\Util;
use React\Stream\WritableStreamInterface;
use Throwable;

/**
 * A connection to a server that may send anything.
 *
 * The WebSocket library reads what arrives on the event loop, where an exception about something it doesn't understand
 * would end the relay, and with it the connections to every other sdrtrunk. Here it only ends this connection. So does
 * a server that sends far more than sdrtrunk would.
 */
class GuardedConnection implements ConnectionInterface
{
    use EventEmitterTrait;

    /**
     * About four times what sdrtrunk sends with 20 calls at once. The library keeps an unfinished message in memory, a few
     * times over while more of it arrives, so this has to stay well below PHP's memory limit of 128 MB.
     */
    private const int BYTES_PER_PERIOD = 4 * 1024 * 1024;

    private const float PERIOD = 10;

    private int $received = 0;

    private float $periodStart = 0;

    public function __construct(private readonly ConnectionInterface $connection)
    {
        $connection->on('data', $this->received(...));

        foreach (['end', 'error', 'close', 'drain'] as $event) {
            $connection->on($event, fn (mixed ...$arguments) => $this->guard(fn () => $this->emit($event, $arguments)));
        }
    }

    public function isReadable(): bool
    {
        return $this->connection->isReadable();
    }

    public function isWritable(): bool
    {
        return $this->connection->isWritable();
    }

    public function pause(): void
    {
        $this->connection->pause();
    }

    public function resume(): void
    {
        $this->connection->resume();
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function pipe(WritableStreamInterface $dest, array $options = []): WritableStreamInterface
    {
        return Util::pipe($this, $dest, $options);
    }

    /**
     * @param  mixed  $data
     */
    public function write($data): bool
    {
        return $this->connection->write($data);
    }

    /**
     * @param  mixed  $data
     */
    public function end($data = null): void
    {
        $this->connection->end($data);
    }

    public function close(): void
    {
        $this->connection->close();
    }

    public function getRemoteAddress(): ?string
    {
        return $this->connection->getRemoteAddress();
    }

    public function getLocalAddress(): ?string
    {
        return $this->connection->getLocalAddress();
    }

    private function received(string $data): void
    {
        $now = hrtime(true) / 1e9;

        if ($now - $this->periodStart >= self::PERIOD) {
            $this->periodStart = $now;
            $this->received = 0;
        }

        $this->received += strlen($data);

        if ($this->received > self::BYTES_PER_PERIOD) {
            $this->close();

            return;
        }

        $this->guard(fn () => $this->emit('data', [$data]));
    }

    private function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            report($e);
            $this->close();
        }
    }
}
