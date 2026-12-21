<?php

namespace App\Relay;

use App\Enums\InstanceStatus;
use App\Jobs\RecordInstanceStatus;
use App\Jobs\SyncDirectory;
use App\Models\Instance;
use App\Sdrtrunk\LiveConnection;
use Closure;
use Ratchet\Client\Connector;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;

/**
 * Holds the connections to every enabled sdrtrunk.
 */
class Relay
{
    private const array TOPICS = ['playlist'];

    /** Aliases are often edited several at a time, so a sync waits for the changes to settle */
    private const float SYNC_DELAY = 2;

    /** @var array<string, array{address: string, connection: LiveConnection}> by instance id */
    private array $connections = [];

    /** @var array<string, array{InstanceStatus, ?string}> last status by instance id */
    private array $statuses = [];

    /** @var array<string, TimerInterface> waiting syncs by instance id */
    private array $syncs = [];

    /**
     * @param  Closure(string): void  $log
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly Connector $connector,
        private readonly Closure $log,
    ) {}

    /**
     * Reads the instances and opens, closes or replaces connections to match.
     */
    public function reload(): void
    {
        $instances = Instance::query()->where('enabled', true)->get()->keyBy('id');

        foreach (array_diff(array_keys($this->connections), $instances->keys()->all()) as $id) {
            $this->disconnect($id);
        }

        foreach ($instances as $id => $instance) {
            $address = $instance->url."\n".$instance->api_token;

            if (($this->connections[$id]['address'] ?? null) !== $address) {
                $this->disconnect($id);
                $this->connect($instance, $address);
            }
        }
    }

    /**
     * Closes every connection.
     */
    public function stop(): void
    {
        foreach (array_keys($this->connections) as $id) {
            $this->disconnect($id);
        }
    }

    private function connect(Instance $instance, string $address): void
    {
        $id = $instance->id;
        $name = $instance->name;

        $connection = new LiveConnection(
            $this->loop,
            $this->connector,
            $instance->url,
            $instance->api_token,
            self::TOPICS,
            onStatus: fn (InstanceStatus $status, ?string $detail) => $this->statusChanged($id, $name, $status, $detail),
            onData: function (string $topic, array $data) use ($id): void {
                if ($topic === 'playlist' && preg_match('/^(alias\.|playlist\.reloaded$)/', (string) ($data['type'] ?? '')) === 1) {
                    $this->requestSync($id);
                }
            },
        );

        $this->connections[$id] = ['address' => $address, 'connection' => $connection];
        $connection->start();
    }

    private function disconnect(string $id): void
    {
        if (! isset($this->connections[$id])) {
            return;
        }

        $this->connections[$id]['connection']->stop();

        if (isset($this->syncs[$id])) {
            $this->loop->cancelTimer($this->syncs[$id]);
        }

        unset($this->connections[$id], $this->syncs[$id], $this->statuses[$id]);

        RecordInstanceStatus::dispatch($id, InstanceStatus::Offline, null, $this->milliseconds());
    }

    private function statusChanged(string $id, string $name, InstanceStatus $status, ?string $detail): void
    {
        // Retries usually fail for the same reason, which needs recording only once
        if (($this->statuses[$id] ?? null) === [$status, $detail]) {
            return;
        }

        $this->statuses[$id] = [$status, $detail];
        ($this->log)(trim("{$name}: {$status->value}. {$detail}"));
        RecordInstanceStatus::dispatch($id, $status, $detail, $this->milliseconds());

        if ($status === InstanceStatus::Online) {
            // Aliases may have changed while the relay wasn't connected
            $this->requestSync($id);
        }
    }

    private function requestSync(string $id): void
    {
        $this->syncs[$id] ??= $this->loop->addTimer(self::SYNC_DELAY, function () use ($id): void {
            unset($this->syncs[$id]);
            SyncDirectory::dispatch($id);
        });
    }

    private function milliseconds(): int
    {
        return (int) (microtime(true) * 1000);
    }
}
