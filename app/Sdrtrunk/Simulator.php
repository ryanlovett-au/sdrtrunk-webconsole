<?php

namespace App\Sdrtrunk;

use Closure;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Message;
use GuzzleHttp\Psr7\Response;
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
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use SplObjectStorage;

/**
 * Stands in for sdrtrunk's web API, for development and tests without a radio.
 *
 * Plays calls and audio that were captured from a real sdrtrunk, over and over. Only what this app uses is here.
 *
 * @phpstan-type RecordedFrame array{ms: int, topic: string, data?: array<string, mixed>, callKey?: int, sequence?: int, packet?: string}
 * @phpstan-type Recording array{system: array<string, mixed>, aliases: list<array<string, mixed>>, durationMs: int, frames: list<RecordedFrame>}
 */
class Simulator
{
    public const string TOKEN = 'simulator';

    private const float TICK = 0.02;

    private const array TOPICS = ['calls', 'audio.live', 'channels.status', 'events', 'playlist'];

    /** @var Recording */
    private array $recording;

    private SocketServer $server;

    private ServerNegotiator $negotiator;

    private TimerInterface $timer;

    /** @var SplObjectStorage<ConnectionInterface, array<int, string>> topics by subscription id, for each client */
    private SplObjectStorage $clients;

    private float $startedAt;

    /** @var array<int, int> versions of the aliases that were changed, by alias id */
    private array $versions = [];

    private int $position = 0;

    private int $round = 0;

    private int $sequence = 0;

    /**
     * @param  string  $address  to listen on, for example 127.0.0.1:8091
     * @param  Closure(string): void|null  $log
     */
    public function __construct(private readonly LoopInterface $loop, string $address, private readonly ?Closure $log = null)
    {
        $this->recording = json_decode((string) file_get_contents(resource_path('simulator/recording.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->negotiator = new ServerNegotiator(new RequestVerifier, new HttpFactory);
        $this->clients = new SplObjectStorage;
        $this->startedAt = hrtime(true) / 1e9;
        $this->server = new SocketServer($address, [], $loop);
        $this->server->on('connection', $this->accept(...));
        $this->timer = $loop->addPeriodicTimer(self::TICK, $this->play(...));
    }

    /**
     * The address clients connect to, which has the chosen port when it was started on port 0.
     */
    public function url(): string
    {
        return str_replace('tcp://', 'http://', (string) $this->server->getAddress());
    }

    /**
     * Changes the aliases and announces it, as when another playlist is loaded.
     *
     * @param  list<array<string, mixed>>  $aliases
     */
    public function setAliases(array $aliases): void
    {
        $this->recording['aliases'] = $aliases;
        $this->publish('playlist', ['type' => 'playlist.reloaded']);
    }

    public function isSubscribed(string $topic): bool
    {
        return array_any(iterator_to_array($this->clients, false), fn (ConnectionInterface $client): bool => in_array($topic, $this->clients[$client], true));
    }

    /**
     * Closes every client with a WebSocket close code.
     */
    public function disconnectClients(int $code): void
    {
        foreach (iterator_to_array($this->clients, false) as $client) {
            $client->end((new Frame(pack('n', $code), true, Frame::OP_CLOSE))->getContents());
        }
    }

    public function close(): void
    {
        $this->loop->cancelTimer($this->timer);
        $this->disconnectClients(1001);
        $this->server->close();
    }

    private function accept(ConnectionInterface $connection): void
    {
        $buffer = '';

        $connection->on('data', $read = function (string $data) use (&$buffer, &$read, $connection): void {
            $buffer .= $data;

            $end = strpos($buffer, "\r\n\r\n");

            // A request with a body is only complete when all of it arrived
            if ($end !== false && preg_match('/^content-length:\s*(\d+)/im', substr($buffer, 0, $end), $length) === 1 && strlen($buffer) < $end + 4 + (int) $length[1]) {
                return;
            }

            if ($end !== false) {
                $connection->removeListener('data', $read);
                $this->respond($connection, Message::parseRequest($buffer));
            }
        });
    }

    private function respond(ConnectionInterface $connection, RequestInterface $request): void
    {
        $path = $request->getUri()->getPath();

        if ($request->getHeaderLine('Authorization') !== 'Bearer '.self::TOKEN) {
            $this->json($connection, 401, ['title' => 'Unauthorized', 'status' => 401]);
        } elseif ($path === ApiClient::BASE_PATH.'/ws') {
            $response = $this->negotiator->handshake($request);
            $connection->write(Message::toString($response));

            if ($response->getStatusCode() === 101) {
                $this->open($connection);
            } else {
                $connection->end();
            }
        } elseif ($path === ApiClient::BASE_PATH.'/system') {
            $this->json($connection, 200, $this->recording['system']);
        } elseif ($path === ApiClient::BASE_PATH.'/auth/me') {
            $this->json($connection, 200, ['permissions' => ['playlist.read', 'playlist.write', 'events.read', 'audio.listen']]);
        } elseif ($path === ApiClient::BASE_PATH.'/aliases' && $request->getMethod() === 'POST') {
            $this->createAlias($connection, (array) json_decode((string) $request->getBody(), true));
        } elseif ($path === ApiClient::BASE_PATH.'/aliases') {
            parse_str($request->getUri()->getQuery(), $query);
            $this->aliases($connection, (int) ($query['cursor'] ?? 0), max(1, (int) ($query['limit'] ?? 50)));
        } elseif (preg_match('#^'.ApiClient::BASE_PATH.'/aliases/(\d+)$#', $path, $match) === 1) {
            $this->alias($connection, $request, (int) $match[1]);
        } else {
            $this->json($connection, 404, ['title' => 'Not found', 'status' => 404]);
        }
    }

    /**
     * A page of aliases in id order. The cursor is the last id of the previous page.
     */
    private function aliases(ConnectionInterface $connection, int $after, int $limit): void
    {
        $remaining = array_values(array_filter($this->recording['aliases'], fn (array $alias): bool => $alias['id'] > $after));
        $page = array_slice($remaining, 0, $limit);

        $this->json($connection, 200, [
            'items' => $page,
            'nextCursor' => isset($remaining[$limit]) ? (string) $remaining[$limit - 1]['id'] : null,
        ]);
    }

    /**
     * An alias: read, changed with a JSON merge patch, or deleted. Changes need the version that was read.
     */
    private function alias(ConnectionInterface $connection, RequestInterface $request, int $id): void
    {
        $index = array_find_key($this->recording['aliases'], fn (array $alias): bool => $alias['id'] === $id);
        $version = '"'.($this->versions[$id] ?? 1).'"';

        if ($index === null) {
            $this->json($connection, 404, ['title' => 'Not found', 'status' => 404]);

            return;
        }

        if ($request->getMethod() === 'GET') {
            $this->json($connection, 200, $this->recording['aliases'][$index], ['ETag' => $version]);

            return;
        }

        if ($request->getHeaderLine('If-Match') !== $version) {
            $this->json($connection, 412, ['title' => 'Precondition failed', 'status' => 412]);

            return;
        }

        if ($request->getMethod() === 'DELETE') {
            array_splice($this->recording['aliases'], $index, 1);
            $this->publish('playlist', ['type' => 'alias.deleted', 'id' => $id]);
            $connection->end(Message::toString(new Response(204, ['Connection' => 'close'])));

            return;
        }

        $alias = array_merge($this->recording['aliases'][$index], (array) json_decode((string) $request->getBody(), true));

        if ($this->invalid($connection, $alias)) {
            return;
        }

        $this->recording['aliases'][$index] = $alias;
        $this->versions[$id] = ($this->versions[$id] ?? 1) + 1;
        $this->publish('playlist', ['type' => 'alias.updated', 'id' => $id]);
        $this->json($connection, 200, $alias, ['ETag' => '"'.$this->versions[$id].'"']);
    }

    /**
     * @param  array<string, mixed>  $alias
     */
    private function createAlias(ConnectionInterface $connection, array $alias): void
    {
        if ($this->invalid($connection, $alias)) {
            return;
        }

        $alias = ['id' => max([0, ...array_column($this->recording['aliases'], 'id')]) + 1] + $alias;
        $this->recording['aliases'][] = $alias;
        $this->publish('playlist', ['type' => 'alias.created', 'id' => $alias['id']]);
        $this->json($connection, 201, $alias, ['ETag' => '"1"']);
    }

    /**
     * Answers an alias that sdrtrunk would refuse.
     *
     * @param  array<string, mixed>  $alias
     */
    private function invalid(ConnectionInterface $connection, array $alias): bool
    {
        $missing = array_filter(['name', 'list'], fn (string $field): bool => trim((string) ($alias[$field] ?? '')) === '');

        if ($missing !== []) {
            $this->json($connection, 400, ['title' => 'Bad request', 'status' => 400, 'detail' => implode(', ', $missing).' is required']);
        }

        return $missing !== [];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function json(ConnectionInterface $connection, int $status, array $body, array $headers = []): void
    {
        $content = (string) json_encode($body);

        $connection->end(Message::toString(new Response($status, [
            'Content-Type' => $status < 300 ? 'application/json' : 'application/problem+json',
            'Content-Length' => (string) strlen($content),
            'Connection' => 'close',
            ...$headers,
        ], $content)));
    }

    private function open(ConnectionInterface $connection): void
    {
        $this->clients[$connection] = [];
        $this->note('Client connected');

        $buffer = new MessageBuffer(
            new CloseFrameChecker,
            fn (MessageInterface $message) => $this->received($connection, json_decode((string) $message, true)),
            function (FrameInterface $frame) use ($connection): void {
                match ($frame->getOpcode()) {
                    Frame::OP_CLOSE => $connection->end($frame->getContents()),
                    Frame::OP_PING => $connection->write((new Frame($frame->getPayload(), true, Frame::OP_PONG))->getContents()),
                    default => null,
                };
            },
        );

        $connection->on('data', $buffer->onData(...));
        $connection->on('close', function () use ($connection): void {
            $this->clients->detach($connection);
            $this->note('Client disconnected');
        });
    }

    private function received(ConnectionInterface $client, mixed $message): void
    {
        $sub = (int) ($message['sub'] ?? 0);
        $topic = $message['topic'] ?? null;

        switch ($message['op'] ?? null) {
            case 'subscribe':
                if (! in_array($topic, self::TOPICS, true)) {
                    $this->text($client, ['op' => 'error', 'sub' => $sub, 'status' => 404, 'title' => 'Not found']);

                    return;
                }

                $this->clients[$client] = [$sub => $topic] + $this->clients[$client];
                $this->text($client, ['op' => 'subscribed', 'sub' => $sub, 'topic' => $topic]);

                if ($topic === 'calls') {
                    $this->data($client, $sub, $topic, ['type' => 'call.snapshot', 'calls' => []]);
                } elseif ($topic === 'channels.status') {
                    $this->data($client, $sub, $topic, ['type' => 'snapshot', 'statuses' => []]);
                }

                return;

            case 'unsubscribe':
                $this->clients[$client] = array_diff_key($this->clients[$client], [$sub => true]);
                $this->text($client, ['op' => 'unsubscribed', 'sub' => $sub]);

                return;

            case 'ping':
                $this->text($client, ['op' => 'pong']);
        }
    }

    /**
     * Sends everything in the recording that is due.
     */
    private function play(): void
    {
        $frames = $this->recording['frames'];
        $elapsed = (hrtime(true) / 1e9 - $this->startedAt) * 1000 - $this->round * $this->recording['durationMs'];

        while ($this->position < count($frames) && $frames[$this->position]['ms'] <= $elapsed) {
            $this->publishFrame($frames[$this->position++]);
        }

        if ($elapsed >= $this->recording['durationMs']) {
            $this->round++;
            $this->position = 0;
        }
    }

    /**
     * @param  RecordedFrame  $frame
     */
    private function publishFrame(array $frame): void
    {
        if (isset($frame['packet'], $frame['callKey'], $frame['sequence'])) {
            $this->publishAudio($this->callKey($frame['callKey']), $frame['sequence'], (string) base64_decode($frame['packet'], true));

            return;
        }

        $data = $frame['data'] ?? [];

        if (isset($data['callKey'])) {
            $data['callKey'] = $this->callKey($data['callKey']);
        }

        if (isset($data['call'])) {
            $now = now();
            $start = $now->copy()->subMilliseconds((int) $data['call']['durationMs']);
            $data['call']['callKey'] = $this->callKey($data['call']['callKey']);
            $data['call']['start'] = $start->toIso8601ZuluString('millisecond');
            $data['call']['startMs'] = $start->getTimestampMs();
            $data['call']['end'] = $data['call']['end'] === null ? null : $now->toIso8601ZuluString('millisecond');
        }

        if (isset($data['event'])) {
            $data['event']['eventKey'] = $this->callKey($data['event']['eventKey']);
            $data['event']['startMs'] = now()->getTimestampMs() - $data['event']['durationMs'];
        }

        $this->publish($frame['topic'], $data);
    }

    /**
     * Each round of the recording is a new set of calls.
     */
    private function callKey(int $recorded): int
    {
        return $this->round * 100 + $recorded;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function publish(string $topic, array $data): void
    {
        $this->eachSubscription($topic, fn (ConnectionInterface $client, int $sub) => $this->data($client, $sub, $topic, $data));
    }

    private function publishAudio(int $callKey, int $sequence, string $packet): void
    {
        $this->eachSubscription('audio.live', function (ConnectionInterface $client, int $sub) use ($callKey, $sequence, $packet): void {
            // Version 1, kind 2 (audio), reserved, subscription, call key, sequence
            $header = pack('CCvVPV', 1, 2, 0, $sub, $callKey, $sequence);
            $client->write((new Frame($header.$packet, true, Frame::OP_BINARY))->getContents());
        });
    }

    /**
     * @param  Closure(ConnectionInterface, int): mixed  $callback
     */
    private function eachSubscription(string $topic, Closure $callback): void
    {
        foreach (iterator_to_array($this->clients, false) as $client) {
            foreach ($this->clients[$client] as $sub => $subscribed) {
                if ($subscribed === $topic) {
                    $callback($client, $sub);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function data(ConnectionInterface $client, int $sub, string $topic, array $data): void
    {
        $this->text($client, ['op' => 'data', 'sub' => $sub, 'topic' => $topic, 'seq' => $this->sequence++, 'data' => $data]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function text(ConnectionInterface $client, array $message): void
    {
        $client->write((new Frame((string) json_encode($message), true, Frame::OP_TEXT))->getContents());
    }

    private function note(string $line): void
    {
        if ($this->log !== null) {
            ($this->log)($line);
        }
    }
}
