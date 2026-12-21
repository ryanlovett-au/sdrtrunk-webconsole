<?php

namespace App\Relay;

/**
 * Consecutive audio packets of one call that are sent to the browsers as one message.
 *
 * sdrtrunk sends 50 packets a second for each call, often many at once. Passing each on by itself to every listener
 * would be most of the relay's work.
 */
class AudioBatch
{
    public const int MAX_PACKETS = 50;

    private const int TYPE_AUDIO = 1;

    /** @var list<string> */
    private array $packets = [];

    public function __construct(private readonly int $callId, private readonly int $firstSequence) {}

    /**
     * Adds a packet, unless it doesn't follow on from the last one or the batch is full.
     */
    public function add(int $sequence, string $packet): bool
    {
        if ($sequence !== $this->firstSequence + count($this->packets) || count($this->packets) >= self::MAX_PACKETS) {
            return false;
        }

        $this->packets[] = $packet;

        return true;
    }

    /**
     * The message, as described in docs/protocol.md.
     */
    public function encode(): string
    {
        $message = pack('CNnC', self::TYPE_AUDIO, $this->callId, $this->firstSequence & 0xFFFF, count($this->packets));

        foreach ($this->packets as $packet) {
            $message .= pack('n', strlen($packet)).$packet;
        }

        return $message;
    }
}
