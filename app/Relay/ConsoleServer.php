<?php

namespace App\Relay;

use Closure;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Message;
use Psr\Http\Message\RequestInterface;
use Ratchet\RFC6455\Handshake\RequestVerifier;
use Ratchet\RFC6455\Handshake\ServerNegotiator;
use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use Ratchet\RFC6455\Messaging\MessageInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use Throwable;

use function React\Promise\resolve;

/**
 * Accepts operators' browsers. The protocol is described in docs/protocol.md.
 */
class ConsoleServer
{
    public const string PATH = '/console';

    /** Close codes. The page asks for a new ticket and connects again, except after "disabled". */
    public const int CLOSE_UNAUTHORIZED = 4401;

    public const int CLOSE_DISABLED = 4403;

    public const int CLOSE_TOO_SLOW = 4408;

    private const int MAX_HEADER_BYTES = 16 * 1024;

    private const int MAX_MESSAGE_BYTES = 512 * 1024;

    private const int MAX_TALKGROUPS = 5000;

    private const int HANDSHAKES_PER_MINUTE = 60;

    private const float HANDSHAKE_TIMEOUT = 10;

    private const float AUTH_TIMEOUT = 5;

    private const float PING_INTERVAL = 30;

    private const float SILENCE_LIMIT = 90;

    private const float SLOW_LIMIT = 30;

    private readonly SocketServer $server;

    private readonly ServerNegotiator $negotiator;

    /** @var list<TimerInterface> */
    private array $timers;

    /** @var array<string, int> recent handshakes by address */
    private array $handshakes = [];

    /** @var array<int, float> when each client was last heard, by object id */
    private array $lastHeard = [];

    /**
     * @param  string  $address  to listen on, for example 127.0.0.1:6006
     * @param  string  $origin  of the pages that may connect, for example https://console.example.com
     * @param  Closure(string): void  $log
     */
    public function __construct(
        private readonly LoopInterface $loop,
        string $address,
        private readonly Switchboard $switchboard,
        private readonly TicketRedeemer $tickets,
        private readonly string $origin,
        private readonly Closure $log,
    ) {
        $this->negotiator = new ServerNegotiator(new RequestVerifier, new HttpFactory);
        $this->server = new SocketServer($address, [], $loop);
        $this->server->on('connection', $this->accept(...));
        $this->timers = [
            $loop->addPeriodicTimer(self::PING_INTERVAL, $this->checkClients(...)),
            $loop->addPeriodicTimer(60, fn () => $this->handshakes = []),
        ];
    }

    /**
     * The address clients connect to, which has the chosen port when it was started on port 0.
     */
    public function url(): string
    {
        return str_replace('tcp://', 'ws://', (string) $this->server->getAddress()).self::PATH;
    }

    /**
     * Ends the connections of a user who may no longer use the console.
     */
    public function disconnectUser(int $userId): void
    {
        foreach ($this->switchboard->clients() as $client) {
            if ($client->userId === $userId) {
                $client->close(self::CLOSE_DISABLED, 'Disabled');
            }
        }
    }

    public function close(): void
    {
        array_map($this->loop->cancelTimer(...), $this->timers);
        $this->server->close();

        foreach ($this->switchboard->clients() as $client) {
            $client->close(1001, 'Restarting');
        }
    }

    private function accept(ConnectionInterface $connection): void
    {
        $buffer = '';
        $timeout = $this->loop->addTimer(self::HANDSHAKE_TIMEOUT, fn () => $connection->close());
        $connection->on('close', fn () => $this->loop->cancelTimer($timeout));

        $connection->on('data', $read = function (string $data) use (&$buffer, &$read, $connection, $timeout): void {
            $buffer .= $data;

            if (str_contains($buffer, "\r\n\r\n")) {
                $connection->removeListener('data', $read);
                $this->loop->cancelTimer($timeout);
                $this->handshake($connection, $buffer);
            } elseif (strlen($buffer) > self::MAX_HEADER_BYTES) {
                $this->refuse($connection, 431, 'Request Header Fields Too Large');
            }
        });
    }

    private function handshake(ConnectionInterface $connection, string $headers): void
    {
        try {
            $request = Message::parseRequest($headers);
        } catch (Throwable) {
            $this->refuse($connection, 400, 'Bad Request');

            return;
        }

        $address = $this->remoteAddress($connection, $request);
        $this->handshakes[$address] = ($this->handshakes[$address] ?? 0) + 1;

        if ($this->handshakes[$address] > self::HANDSHAKES_PER_MINUTE) {
            $this->refuse($connection, 429, 'Too Many Requests');
        } elseif ($request->getUri()->getPath() !== self::PATH) {
            $this->refuse($connection, 404, 'Not Found');
        } elseif (! hash_equals($this->origin, $request->getHeaderLine('Origin'))) {
            // Another site's page must not be able to use the browser of a signed-in operator
            $this->refuse($connection, 403, 'Forbidden');
        } else {
            $response = $this->negotiator->handshake($request);
            $connection->write(Message::toString($response));

            if ($response->getStatusCode() === 101) {
                $this->open($connection);
            } else {
                $connection->end();
            }
        }
    }

    /**
     * Waits for the ticket, then hands the connection to the switchboard.
     */
    private function open(ConnectionInterface $connection): void
    {
        $client = null;
        $authenticating = false;
        $timeout = $this->loop->addTimer(self::AUTH_TIMEOUT, fn () => $this->reject($connection));

        $receive = function (MessageInterface $message) use ($connection, $timeout, &$client, &$authenticating): void {
            $data = $message->isBinary() ? null : json_decode((string) $message, true);

            if (! is_array($data)) {
                return;
            }

            if ($client !== null) {
                $this->received($client, $data);
            } elseif (! $authenticating) {
                $authenticating = true;

                $this->authenticate($data)->then(function (?int $userId) use ($connection, $timeout, &$client): void {
                    $this->loop->cancelTimer($timeout);

                    if (! $connection->isWritable()) {
                        return;
                    }

                    if ($userId === null) {
                        $this->reject($connection);

                        return;
                    }

                    $client = new ConsoleClient($userId, $connection);
                    $this->lastHeard[spl_object_id($client)] = $this->now();
                    $this->switchboard->addClient($client);
                    ($this->log)("User {$userId} connected.");
                }, function (Throwable $e) use ($connection): void {
                    ($this->log)('A ticket could not be checked: '.$e->getMessage());
                    $this->reject($connection);
                });
            }
        };

        $buffer = new MessageBuffer(
            new CloseFrameChecker,
            $receive,
            function (FrameInterface $frame) use ($connection): void {
                match ($frame->getOpcode()) {
                    Frame::OP_CLOSE => $connection->end($frame->getContents()),
                    Frame::OP_PING => $connection->write((new Frame($frame->getPayload(), true, Frame::OP_PONG))->getContents()),
                    default => null,
                };
            },
            maxMessagePayloadSize: self::MAX_MESSAGE_BYTES,
            maxFramePayloadSize: self::MAX_MESSAGE_BYTES,
            sender: $connection->write(...),
        );

        $connection->on('data', function (string $data) use ($buffer, &$client): void {
            if ($client !== null) {
                // Any data counts, including the answer to a ping
                $this->lastHeard[spl_object_id($client)] = $this->now();
            }

            $buffer->onData($data);
        });

        $connection->on('close', function () use ($timeout, &$client): void {
            $this->loop->cancelTimer($timeout);

            if ($client !== null) {
                unset($this->lastHeard[spl_object_id($client)]);
                $this->switchboard->removeClient($client);
                ($this->log)("User {$client->userId} disconnected.");
            }
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return PromiseInterface<int|null>
     */
    private function authenticate(array $data): PromiseInterface
    {
        $ticket = $data['ticket'] ?? null;

        return ($data['type'] ?? null) === 'auth' && is_string($ticket) && $ticket !== ''
            ? $this->tickets->redeem($ticket)
            : resolve(null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function received(ConsoleClient $client, array $data): void
    {
        // Browsers can't see WebSocket pings, so the page has its own to find out that a connection is dead
        if (($data['type'] ?? null) === 'ping') {
            $client->send('{"type":"pong"}');

            return;
        }

        if (($data['type'] ?? null) !== 'subscribe' || ! is_array($data['talkgroups'] ?? null)) {
            return;
        }

        $talkgroups = [];

        foreach (array_slice($data['talkgroups'], 0, self::MAX_TALKGROUPS) as $talkgroup) {
            if (is_array($talkgroup) && is_string($talkgroup['id'] ?? null)) {
                $talkgroups[$talkgroup['id']] = ($talkgroup['audio'] ?? false) === true;
            }
        }

        $this->switchboard->subscribe($client, $talkgroups, ($data['calls'] ?? null) === 'all');
    }

    private function checkClients(): void
    {
        foreach ($this->switchboard->clients() as $client) {
            if ($this->now() - ($this->lastHeard[spl_object_id($client)] ?? 0) > self::SILENCE_LIMIT) {
                $client->abort();
            } elseif ($client->blockedFor() > self::SLOW_LIMIT) {
                $client->close(self::CLOSE_TOO_SLOW, 'Too slow');
                $client->abort();
            } else {
                $client->ping();
            }
        }
    }

    /**
     * Closes a WebSocket that didn't bring a valid ticket.
     */
    private function reject(ConnectionInterface $connection): void
    {
        $connection->end((new Frame(pack('n', self::CLOSE_UNAUTHORIZED).'Unauthorized', true, Frame::OP_CLOSE))->getContents());
    }

    /**
     * Answers a request that doesn't become a WebSocket.
     */
    private function refuse(ConnectionInterface $connection, int $status, string $reason): void
    {
        $connection->removeAllListeners('data');
        $connection->end("HTTP/1.1 {$status} {$reason}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    }

    /**
     * nginx sets X-Real-IP itself, so a browser can't choose it. The relay only listens on this machine.
     */
    private function remoteAddress(ConnectionInterface $connection, RequestInterface $request): string
    {
        return $request->getHeaderLine('X-Real-IP')
            ?: (string) parse_url((string) $connection->getRemoteAddress(), PHP_URL_HOST);
    }

    private function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
