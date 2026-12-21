<?php

namespace App\Sdrtrunk;

/**
 * 20 milliseconds of a call's audio, as sdrtrunk encoded it with Opus.
 */
readonly class AudioPacket
{
    private const int HEADER_BYTES = 20;

    private const int VERSION = 1;

    private const int KIND_AUDIO = 2;

    /**
     * @param  int  $sequence  counts the packets of the call, from 0
     */
    public function __construct(public int $callKey, public int $sequence, public string $data) {}

    /**
     * Reads a binary message of the live WebSocket.
     *
     * @return self|null null when it isn't audio in the form this app knows
     */
    public static function fromFrame(string $frame): ?self
    {
        if (strlen($frame) <= self::HEADER_BYTES) {
            return null;
        }

        /** @var array{version: int, kind: int, callKey: int, sequence: int} $header */
        $header = unpack('Cversion/Ckind/x6/PcallKey/Vsequence', $frame);

        return $header['version'] === self::VERSION && $header['kind'] === self::KIND_AUDIO
            ? new self($header['callKey'], $header['sequence'], substr($frame, self::HEADER_BYTES))
            : null;
    }
}
