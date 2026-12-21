<?php

namespace Tests\Fixtures;

use Evenement\EventEmitter;
use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use Ratchet\RFC6455\Messaging\MessageInterface;
use React\Socket\ConnectionInterface;
use React\Stream\WritableStreamInterface;

/**
 * Keeps the WebSocket messages that are written to it.
 */
class FakeConnection extends EventEmitter implements ConnectionInterface
{
    /** @var list<array<string, mixed>> */
    private array $messages = [];

    /** @var list<string> */
    public array $binary = [];

    /** Whether it keeps up with what is written */
    public bool $keepsUp = true;

    private MessageBuffer $buffer;

    public function __construct()
    {
        $this->buffer = new MessageBuffer(
            new CloseFrameChecker,
            function (MessageInterface $message): void {
                if ($message->isBinary()) {
                    $this->binary[] = (string) $message;
                } else {
                    $this->messages[] = json_decode((string) $message, true);
                }
            },
            expectMask: false,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function messages(string $type): array
    {
        return array_values(array_filter($this->messages, fn (array $message): bool => $message['type'] === $type));
    }

    /**
     * @return list<string>
     */
    public function types(): array
    {
        return array_column($this->messages, 'type');
    }

    public function write($data): bool
    {
        $this->buffer->onData($data);

        return $this->keepsUp;
    }

    public function end($data = null): void {}

    public function close(): void {}

    public function pause(): void {}

    public function resume(): void {}

    public function isReadable(): bool
    {
        return true;
    }

    public function isWritable(): bool
    {
        return true;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function pipe(WritableStreamInterface $dest, array $options = []): WritableStreamInterface
    {
        return $dest;
    }

    public function getRemoteAddress(): ?string
    {
        return null;
    }

    public function getLocalAddress(): ?string
    {
        return null;
    }
}
