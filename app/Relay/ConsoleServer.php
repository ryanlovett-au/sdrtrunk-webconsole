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
 *
 * Anybody can connect, and only the ticket tells who is an operator. So until that has been redeemed, a connection gets
 * little time, may send very little, and only so many can wait at once.
 */
class ConsoleServer
{
    public const string PATH = '/console';

    /** Close codes. The page asks for a new ticket and connects again, except after "disabled". */
    public const int CLOSE_UNAUTHORIZED = 4401;

    public const int CLOSE_DISABLED = 4403;

    public const int CLOSE_TOO_SLOW = 4408;

    public const int CLOSE_TOO_MANY = 4429;

    private const int MAX_HEADER_BYTES = 16 * 1024;

    private const int MAX_MESSAGE_BYTES = 512 * 1024;

    /** Before signing in, for which the page sends one message of about 100 bytes */
    private const int MAX_BYTES_BEFORE_SIGN_IN = 8 * 1024;

    private const int MAX_TALKGROUPS = 5000;

    /** The event loop ends when it has 1,024 connections, which includes those to sdrtrunk and Redis */
    private const int MAX_CONNECTIONS = 800;

    private const int MAX_CONNECTIONS_PER_USER = 20;

    private const int MAX_WAITING = 200;

    private const int MAX_WAITING_PER_ADDRESS = 20;

    private const int HANDSHAKES_PER_MINUTE = 60;

    private const float HANDSHAKE_TIMEOUT = 10;

    private const float AUTH_TIMEOUT = 5;

    /** How long a connection that is refused gets to take the reason */
    private const float CLOSE_TIMEOUT = 2;

    private const float PING_INTERVAL = 30;

    private const float SILENCE_LIMIT = 90;

    private const float SLOW_LIMIT = 30;

    private readonly SocketServer $server;

    private readonly ServerNegotiator $negotiator;

    /** @var list<TimerInterface> */
    private array $timers;

    /** @var array<string, int> recent handshakes by address */
    private array $handshakes = [];

    private int $connections = 0;

    /** @var array<int, string> addresses of the connections that haven't signed in, by object id */
    private array $waiting = [];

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
        private readonly ConsoleAccess $access,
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

    /**
     * Ends the connections of users who were disabled or got a new password. Called now and then, in case the message
     * that says so was missed.
     */
    public function checkAccess(): void
    {
        $clients = $this->switchboard->clients();

        if ($clients === []) {
            return;
        }

        $valid = $this->access->check(array_values(array_unique(array_map(fn (ConsoleClient $client): string => $client->grant, $clients))));

        foreach ($clients as $client) {
            if (! isset($valid[$client->grant])) {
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
        if ($this->connections >= self::MAX_CONNECTIONS || count($this->waiting) >= self::MAX_WAITING) {
            $connection->close();

            return;
        }

        $id = spl_object_id($connection);
        $this->connections++;
        $this->waiting[$id] = '';
        $connection->on('close', function () use ($id): void {
            $this->connections--;
            unset($this->waiting[$id]);
        });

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

        // Another site's page must not be able to use the browser of a signed-in operator. Those attempts are not
        // counted, or the page could use up the operator's own.
        if ($request->getUri()->getPath() !== self::PATH) {
            $this->refuse($connection, 404, 'Not Found');

            return;
        }

        if (! hash_equals($this->origin, $request->getHeaderLine('Origin'))) {
            $this->refuse($connection, 403, 'Forbidden');

            return;
        }

        $address = $this->remoteAddress($connection, $request);
        $this->handshakes[$address] = ($this->handshakes[$address] ?? 0) + 1;
        $this->waiting[spl_object_id($connection)] = $address;

        if ($this->handshakes[$address] > self::HANDSHAKES_PER_MINUTE || count(array_keys($this->waiting, $address, true)) > self::MAX_WAITING_PER_ADDRESS) {
            $this->refuse($connection, 429, 'Too Many Requests');
        } else {
            $response = $this->negotiator->handshake($request);
            $connection->write(Message::toString($response));

            if ($response->getStatusCode() === 101) {
                $this->open($connection);
            } else {
                $this->end($connection);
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

                $this->authenticate($data)->then(function (?string $grant) use ($connection, $timeout, &$client): void {
                    $this->loop->cancelTimer($timeout);

                    if (! $connection->isWritable()) {
                        return;
                    }

                    // The user can have been disabled since the ticket was issued
                    $userId = $grant === null ? null : $this->access->check([$grant])[$grant] ?? null;

                    if ($grant === null || $userId === null) {
                        $this->reject($connection);

                        return;
                    }

                    if (count(array_filter($this->switchboard->clients(), fn (ConsoleClient $client): bool => $client->userId === $userId)) >= self::MAX_CONNECTIONS_PER_USER) {
                        $this->reject($connection, self::CLOSE_TOO_MANY, 'Too many consoles');

                        return;
                    }

                    unset($this->waiting[spl_object_id($connection)]);
                    $client = new ConsoleClient($userId, $connection, $grant);
                    $this->lastHeard[spl_object_id($client)] = $this->now();
                    $this->switchboard->addClient($client);
                    ($this->log)("User {$userId} connected.");
                })->catch(function (Throwable $e) use ($connection): void {
                    ($this->log)('A ticket could not be checked: '.$e->getMessage());
                    $this->reject($connection);
                });
            }
        };

        $buffer = new LimitedMessageBuffer(
            new CloseFrameChecker,
            $receive,
            function (FrameInterface $frame) use ($connection): void {
                match ($frame->getOpcode()) {
                    Frame::OP_CLOSE => $this->end($connection, $frame->getContents()),
                    Frame::OP_PING => $connection->write((new Frame($frame->getPayload(), true, Frame::OP_PONG))->getContents()),
                    default => null,
                };
            },
            maxMessagePayloadSize: self::MAX_MESSAGE_BYTES,
            maxFramePayloadSize: self::MAX_MESSAGE_BYTES,
            sender: $connection->write(...),
        );

        $received = 0;

        $connection->on('data', function (string $data) use ($buffer, $connection, &$received, &$client): void {
            if ($client !== null) {
                // Any data counts, including the answer to a ping
                $this->lastHeard[spl_object_id($client)] = $this->now();
            } elseif (($received += strlen($data)) > self::MAX_BYTES_BEFORE_SIGN_IN) {
                $connection->close();

                return;
            }

            try {
                $buffer->onData($data);
            } catch (TooManyFramesException) {
                $connection->close();
            }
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
     * @return PromiseInterface<string|null>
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
    private function reject(ConnectionInterface $connection, int $code = self::CLOSE_UNAUTHORIZED, string $reason = 'Unauthorized'): void
    {
        $this->end($connection, (new Frame(pack('n', $code).$reason, true, Frame::OP_CLOSE))->getContents());
    }

    /**
     * Closes a connection once it took the last data, or without that when it doesn't take it.
     */
    private function end(ConnectionInterface $connection, ?string $data = null): void
    {
        $timeout = $this->loop->addTimer(self::CLOSE_TIMEOUT, fn () => $connection->close());
        $connection->on('close', fn () => $this->loop->cancelTimer($timeout));
        $connection->end($data);
    }

    /**
     * Answers a request that doesn't become a WebSocket.
     */
    private function refuse(ConnectionInterface $connection, int $status, string $reason): void
    {
        $connection->removeAllListeners('data');
        $this->end($connection, "HTTP/1.1 {$status} {$reason}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    }

    /**
     * nginx sets X-Real-IP itself, so a browser can't choose it. The relay only listens on this machine.
     *
     * One subscriber usually has a whole /64 of IPv6 addresses, which count as one.
     */
    private function remoteAddress(ConnectionInterface $connection, RequestInterface $request): string
    {
        $address = $request->getHeaderLine('X-Real-IP')
            ?: (string) parse_url((string) $connection->getRemoteAddress(), PHP_URL_HOST);

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false || str_starts_with($address, '::ffff:')) {
            return $address;
        }

        return bin2hex(substr((string) inet_pton($address), 0, 8));
    }

    private function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
