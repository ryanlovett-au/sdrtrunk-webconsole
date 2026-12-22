<?php

namespace App\Relay;

use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use Ratchet\RFC6455\Messaging\MessageInterface;

/**
 * Reads the WebSocket messages of a browser, and gives up on one that sends too many frames.
 *
 * The limits of the library are on the size of the content. A frame can be empty, but still takes memory and time.
 */
class LimitedMessageBuffer extends MessageBuffer
{
    /** Browsers split a long message into a few frames. The answers to pings count too. */
    private const int FRAMES_PER_MESSAGE = 100;

    private const int FRAMES_PER_PERIOD = 300;

    private const float PERIOD = 10;

    private int $inMessage = 0;

    private int $inPeriod = 0;

    private float $periodStart = 0;

    /**
     * @return MessageInterface&iterable<FrameInterface>
     */
    public function newMessage(): MessageInterface
    {
        $this->inMessage = 0;

        return parent::newMessage();
    }

    /**
     * @throws TooManyFramesException
     */
    public function newFrame(?string $payload = null, bool $final = true, int $opcode = Frame::OP_TEXT): FrameInterface
    {
        $now = hrtime(true) / 1e9;

        if ($now - $this->periodStart >= self::PERIOD) {
            $this->periodStart = $now;
            $this->inPeriod = 0;
        }

        if (++$this->inMessage > self::FRAMES_PER_MESSAGE || ++$this->inPeriod > self::FRAMES_PER_PERIOD) {
            throw new TooManyFramesException;
        }

        return parent::newFrame($payload, $final, $opcode);
    }
}
