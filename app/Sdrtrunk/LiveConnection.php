<?php

namespace App\Sdrtrunk;

use App\Enums\InstanceStatus;
use Closure;
use DomainException;
use Ratchet\Client\Connector;
use Ratchet\Client\WebSocket;
use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\RFC6455\Messaging\MessageInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use Throwable;

/**
 * Keeps a WebSocket open to one sdrtrunk, on the relay's event loop.
 *
 * Subscribes to the given topics each time it connects, and reconnects with a growing delay. Nothing here may block:
 * one relay process serves every connection.
 */
class LiveConnection
{
    /** Close code sdrtrunk uses when the token is no longer valid */
    private const int CLOSE_UNAUTHORIZED = 4001;

    private const float PING_INTERVAL = 30;

    private const float SILENCE_LIMIT = 90;

    private const float RETRY_MIN = 2;

    private const float RETRY_MAX = 60;

    /** A refused token is tried again now and then, in case it was put right in sdrtrunk */
    private const float RETRY_REJECTED = 300;

    private ?WebSocket $socket = null;

    private ?TimerInterface $retryTimer = null;

    private ?TimerInterface $pingTimer = null;

    private float $retryDelay = self::RETRY_MIN;

    private float $lastHeard = 0;

    private bool $stopped = false;

    /** @var array<string, int> subscription numbers by topic, on the open connection */
    private array $subscriptions = [];

    private int $lastSubscription = 0;

    /**
     * @param  array<string, array<string, mixed>>  $topics  the parameters of each topic to subscribe to
     * @param  Closure(InstanceStatus, ?string): void  $onStatus
     * @param  Closure(string, array<string, mixed>): void  $onData  receives the topic and the message's data
     * @param  Closure(string): void|null  $onBinary  receives audio frames
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Connector $connector,
        private readonly string $url,
        #[\SensitiveParameter] private readonly string $token,
        private array $topics,
        private readonly Closure $onStatus,
        private readonly Closure $onData,
        private readonly ?Closure $onBinary = null,
    ) {}

    public function start(): void
    {
        $this->connect();
    }

    /**
     * Closes the connection for good.
     */
    public function stop(): void
    {
        $this->stopped = true;
        $this->cancelTimers();
        $this->disconnect();
    }

    /**
     * Adds a topic, now and each time it connects.
     *
     * @param  array<string, mixed>  $params
     */
    public function subscribe(string $topic, array $params = []): void
    {
        $this->topics[$topic] = $params;

        if ($this->socket !== null && ! isset($this->subscriptions[$topic])) {
            $this->subscriptions[$topic] = ++$this->lastSubscription;
            $this->send(['op' => 'subscribe', 'sub' => $this->lastSubscription, 'topic' => $topic, 'params' => (object) $params]);
        }
    }

    public function unsubscribe(string $topic): void
    {
        unset($this->topics[$topic]);

        if (isset($this->subscriptions[$topic])) {
            $this->send(['op' => 'unsubscribe', 'sub' => $this->subscriptions[$topic]]);
            unset($this->subscriptions[$topic]);
        }
    }

    private function connect(): void
    {
        $this->retryTimer = null;

        ($this->connector)($this->socketUrl(), [], ['Authorization' => 'Bearer '.$this->token])->then(
            $this->opened(...),
            function (Throwable $error): void {
                if (! $this->stopped) {
                    $this->failed($this->explain($error));
                }
            },
        );
    }

    private function opened(WebSocket $socket): void
    {
        if ($this->stopped) {
            $socket->close();

            return;
        }

        $this->socket = $socket;
        $this->lastHeard = $this->now();
        $this->retryDelay = self::RETRY_MIN;

        $socket->on('message', function (MessageInterface $message): void {
            $this->lastHeard = $this->now();
            $this->received($message);
        });

        // sdrtrunk also pings; the client library answers those itself
        $socket->on('ping', fn () => $this->lastHeard = $this->now());

        $socket->on('close', function (?int $code = null) use ($socket): void {
            // Already replaced or stopped
            if ($this->socket !== $socket) {
                return;
            }

            $this->socket = null;
            $this->failed($code === self::CLOSE_UNAUTHORIZED
                ? ApiException::fromStatus(401)
                : new ApiException(__('The connection was lost.')));
        });

        $this->subscriptions = [];

        foreach ($this->topics as $topic => $params) {
            $this->subscribe($topic, $params);
        }

        $this->pingTimer = $this->loop->addPeriodicTimer(self::PING_INTERVAL, function (): void {
            if ($this->now() - $this->lastHeard > self::SILENCE_LIMIT) {
                $this->drop(__('sdrtrunk stopped answering.'));

                return;
            }

            $this->send(['op' => 'ping']);
        });

        ($this->onStatus)(InstanceStatus::Online, null);
    }

    /**
     * @param  MessageInterface<FrameInterface>  $message
     */
    private function received(MessageInterface $message): void
    {
        if ($message->isBinary()) {
            if ($this->onBinary !== null) {
                ($this->onBinary)((string) $message);
            }

            return;
        }

        $envelope = json_decode((string) $message, true);

        if (! is_array($envelope)) {
            return;
        }

        if (($envelope['op'] ?? null) === 'data' && is_array($envelope['data'] ?? null)) {
            ($this->onData)((string) ($envelope['topic'] ?? ''), $envelope['data']);
        } elseif (($envelope['op'] ?? null) === 'error') {
            // Every topic is needed, so a refused subscription is a token without the right permissions
            $error = ApiException::fromStatus((int) ($envelope['status'] ?? 0), $envelope['title'] ?? null);

            $this->disconnect();
            $this->failed($error);
        }
    }

    /**
     * Closes a connection that is no longer usable, and tries again.
     */
    private function drop(string $reason): void
    {
        $this->disconnect();
        $this->failed(new ApiException($reason));
    }

    private function disconnect(): void
    {
        // Forgotten before it is closed, so that closing it isn't handled as a lost connection
        $socket = $this->socket;
        $this->socket = null;
        $socket?->close();
    }

    private function failed(ApiException $error): void
    {
        $this->cancelTimers();

        ($this->onStatus)($error->tokenRefused ? InstanceStatus::Rejected : InstanceStatus::Offline, $error->getMessage());

        if ($error->tokenRefused) {
            $delay = self::RETRY_REJECTED;
        } else {
            $delay = $this->retryDelay * (0.75 + lcg_value() * 0.5);
            $this->retryDelay = min($this->retryDelay * 2, self::RETRY_MAX);
        }

        $this->retryTimer = $this->loop->addTimer($delay, $this->connect(...));
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function send(array $message): void
    {
        $this->socket?->send((string) json_encode($message));
    }

    private function cancelTimers(): void
    {
        foreach ([$this->retryTimer, $this->pingTimer] as $timer) {
            if ($timer !== null) {
                $this->loop->cancelTimer($timer);
            }
        }

        $this->retryTimer = $this->pingTimer = null;
    }

    private function explain(Throwable $error): ApiException
    {
        // The client library reports a refused upgrade with the whole HTTP response as the message
        if ($error instanceof DomainException && preg_match('#^HTTP/[\d.]+ (\d{3})#', $error->getMessage(), $match)) {
            return ApiException::fromStatus((int) $match[1], $error->getMessage());
        }

        return new ApiException(__('No answer from :url.', ['url' => $this->url]));
    }

    /**
     * Seconds on a clock that is not affected by changes to the system time.
     */
    private function now(): float
    {
        return hrtime(true) / 1e9;
    }

    private function socketUrl(): string
    {
        return preg_replace('#^http#i', 'ws', rtrim($this->url, '/')).ApiClient::BASE_PATH.'/ws';
    }
}
