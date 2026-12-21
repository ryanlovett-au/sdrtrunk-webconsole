<?php

namespace App\Console\Commands;

use App\Relay\Relay;
use App\Relay\RelayControl;
use Clue\React\Redis\Factory as RedisFactory;
use Illuminate\Console\Command;
use Ratchet\Client\Connector;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Socket\Connector as SocketConnector;
use Throwable;

class RunRelay extends Command
{
    protected $signature = 'console:relay';

    protected $description = 'Run the relay, which stays connected to every sdrtrunk';

    /** Picks up changes even when a Redis message was missed */
    private const float RELOAD_INTERVAL = 60;

    public function handle(RelayControl $control): int
    {
        $loop = Loop::get();
        $relay = new Relay(
            $loop,
            new Connector($loop, new SocketConnector(['timeout' => 10], $loop)),
            fn (string $line) => $this->line('['.now()->toDateTimeString().'] '.$line),
        );

        $reload = fn () => $this->guard($relay->reload(...));

        $reload();
        $loop->addPeriodicTimer(self::RELOAD_INTERVAL, $reload);

        $this->guard($control->beat(...));
        $loop->addPeriodicTimer(RelayControl::HEARTBEAT_INTERVAL, fn () => $this->guard($control->beat(...)));

        $stop = function () use ($loop, $relay, $control): void {
            $this->guard($relay->stop(...));
            $this->guard($control->stopped(...));
            $loop->stop();
        };

        foreach ([SIGTERM, SIGINT] as $signal) {
            $loop->addSignal($signal, $stop);
        }

        $this->listenForControlMessages($loop, [
            RelayControl::INSTANCES_CHANGED => $reload,
            RelayControl::STOP => $stop,
        ]);

        $this->info('Relay running. Press Ctrl+C to stop.');
        $loop->run();

        return self::SUCCESS;
    }

    /**
     * Subscribes to the channel that {@see RelayControl} publishes on.
     *
     * @param  array<string, callable(): mixed>  $handlers  by message type
     */
    private function listenForControlMessages(LoopInterface $loop, array $handlers): void
    {
        $redis = (new RedisFactory($loop))->createLazyClient($this->redisUri());

        // phpredis adds the prefix to the channel when it publishes
        $channel = config('database.redis.options.prefix', '').config('relay.redis_channel');

        $redis->on('message', function (string $channel, string $message) use ($handlers): void {
            $handler = $handlers[json_decode($message, true)['type'] ?? ''] ?? null;

            if ($handler !== null) {
                $handler();
            }
        });

        $subscribe = function () use (&$subscribe, $redis, $channel, $loop): void {
            $redis->__call('subscribe', [$channel])->then(null, function (Throwable $e) use (&$subscribe, $loop): void {
                $this->warn('Redis is not available: '.$e->getMessage());
                $loop->addTimer(5, $subscribe);
            });
        };

        // The client connects again when it is next used, but does not subscribe again by itself
        $redis->on('unsubscribe', fn () => $loop->addTimer(1, $subscribe));

        $subscribe();
    }

    private function redisUri(): string
    {
        $config = config('database.redis.default');

        return sprintf(
            '%s://%s%s:%d/%d',
            ($config['scheme'] ?? null) === 'tls' ? 'rediss' : 'redis',
            filled($config['password'] ?? null) ? rawurlencode((string) ($config['username'] ?? '')).':'.rawurlencode((string) $config['password']).'@' : '',
            $config['host'] ?? '127.0.0.1',
            (int) ($config['port'] ?? 6379),
            (int) ($config['database'] ?? 0),
        );
    }

    /**
     * Runs something that uses the database or cache, so that a short outage doesn't end the relay.
     *
     * @param  callable(): mixed  $callback
     */
    private function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            report($e);
            $this->error($e->getMessage());
        }
    }
}
