<?php

namespace App\Relay;

use App\Enums\InstanceStatus;
use App\Jobs\RecordEncryptionHistory;
use App\Jobs\RecordInstanceStatus;
use App\Jobs\SyncDirectory;
use App\Models\Instance;
use App\Sdrtrunk\AudioPacket;
use App\Sdrtrunk\LiveConnection;
use Closure;
use Ratchet\Client\Connector;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use Throwable;

/**
 * Holds the connections to every enabled sdrtrunk, and passes what they report to the switchboard.
 */
class Relay
{
    private const array TOPICS = [
        // Progress messages only say that a call is still going on
        'calls' => ['progressIntervalMs' => 0],
        'channels.status' => [],
        // Encrypted calls are only reported here
        'events' => [],
        'playlist' => [],
    ];

    private const string AUDIO_TOPIC = 'audio.live';

    private const float ENCRYPTED_CALLS_INTERVAL = 0.5;

    /** How long audio packets are collected before they are passed on */
    private const float AUDIO_INTERVAL = 0.04;

    /** Aliases are often edited several at a time, so a sync waits for the changes to settle */
    private const float SYNC_DELAY = 2;

    /** @var array<string, array{address: string, connection: LiveConnection}> by instance id */
    private array $connections = [];

    /** @var array<string, string> names and radio systems the switchboard has, by instance id */
    private array $names = [];

    /** @var array<string, int|null> when the talkgroups that the switchboard has were synced, by instance id */
    private array $syncedAt = [];

    private ?TimerInterface $audioTimer = null;

    private ?TimerInterface $encryptedTimer = null;

    private readonly Switchboard $switchboard;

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
    ) {
        $this->switchboard = new Switchboard($this->audioWanted(...), new EncryptionHistory($this->encryptionLearned(...)));
    }

    public function switchboard(): Switchboard
    {
        return $this->switchboard;
    }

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

            $named = $instance->name."\n".$instance->systemKey();

            if (($this->names[$id] ?? null) !== $named) {
                $this->names[$id] = $named;
                $this->switchboard->setInstance($id, $instance->name, $instance->systemKey());
            }

            $syncedAt = $instance->directory_synced_at?->getTimestamp();

            if (($this->syncedAt[$id] ?? null) !== $syncedAt) {
                $this->syncedAt[$id] = $syncedAt;
                $talkgroups = $instance->talkgroups()->current()->get();

                foreach ($talkgroups as $talkgroup) {
                    $this->switchboard->encryption()->remember($talkgroup->id, $talkgroup->only(['normally_encrypted', 'encrypted_streak', 'clear_streak']));
                }

                $this->switchboard->setIndex($id, new TalkgroupIndex($talkgroups));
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
            // sdrtrunk only encodes audio while someone asks for it
            self::TOPICS + ($this->switchboard->isAudioWanted() ? [self::AUDIO_TOPIC => []] : []),
            onStatus: fn (InstanceStatus $status, ?string $detail) => $this->statusChanged($id, $name, $status, $detail),
            onData: fn (string $topic, array $data) => $this->received($id, $topic, $data),
            onBinary: fn (string $frame) => $this->audioReceived($id, $frame),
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

        unset($this->connections[$id], $this->syncs[$id], $this->statuses[$id], $this->names[$id], $this->syncedAt[$id]);
        $this->switchboard->removeInstance($id);

        $this->attempt(fn () => RecordInstanceStatus::dispatch($id, InstanceStatus::Offline, null, $this->milliseconds()));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function received(string $id, string $topic, array $data): void
    {
        try {
            match ($topic) {
                'calls' => $this->switchboard->callData($id, $data),
                'events' => $this->eventReceived($id, $data),
                'channels.status' => $this->switchboard->channelData($id, $data),
                'playlist' => $this->playlistChanged($id, (string) ($data['type'] ?? '')),
                default => null,
            };
        } catch (Throwable $e) {
            // A message this app doesn't understand must not end the relay
            report($e);
            ($this->log)("A {$topic} message from sdrtrunk was not understood: {$e->getMessage()}");
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function eventReceived(string $id, array $data): void
    {
        $this->switchboard->eventData($id, $data, $this->milliseconds());

        if ($this->switchboard->hasEncryptedCalls()) {
            $this->encryptedTimer ??= $this->loop->addPeriodicTimer(self::ENCRYPTED_CALLS_INTERVAL, function (): void {
                $this->switchboard->endQuietEncryptedCalls($this->milliseconds());

                if (! $this->switchboard->hasEncryptedCalls() && $this->encryptedTimer !== null) {
                    $this->loop->cancelTimer($this->encryptedTimer);
                    $this->encryptedTimer = null;
                }
            });
        }
    }

    private function audioReceived(string $id, string $frame): void
    {
        $packet = AudioPacket::fromFrame($frame);

        if ($packet !== null) {
            $this->switchboard->audioPacket($id, $packet);

            $this->audioTimer ??= $this->loop->addTimer(self::AUDIO_INTERVAL, function (): void {
                $this->audioTimer = null;
                $this->switchboard->sendAudio();
            });
        }
    }

    /**
     * @param  array{normally_encrypted: bool, encrypted_streak: int, clear_streak: int}  $history
     */
    private function encryptionLearned(string $talkgroupId, array $history): void
    {
        $this->attempt(fn () => RecordEncryptionHistory::dispatch($talkgroupId, $history['normally_encrypted'], $history['encrypted_streak'], $history['clear_streak'], $this->milliseconds()));
    }

    private function audioWanted(bool $wanted): void
    {
        foreach ($this->connections as ['connection' => $connection]) {
            $wanted ? $connection->subscribe(self::AUDIO_TOPIC) : $connection->unsubscribe(self::AUDIO_TOPIC);
        }
    }

    private function playlistChanged(string $id, string $type): void
    {
        if (str_starts_with($type, 'alias.') || $type === 'playlist.reloaded') {
            $this->requestSync($id);
        }
    }

    private function statusChanged(string $id, string $name, InstanceStatus $status, ?string $detail): void
    {
        $this->switchboard->setOnline($id, $status === InstanceStatus::Online);

        // Retries usually fail for the same reason, which needs recording only once
        if (($this->statuses[$id] ?? null) === [$status, $detail]) {
            return;
        }

        $this->statuses[$id] = [$status, $detail];
        ($this->log)(trim("{$name}: {$status->value}. {$detail}"));
        $this->attempt(fn () => RecordInstanceStatus::dispatch($id, $status, $detail, $this->milliseconds()));

        if ($status === InstanceStatus::Online) {
            // Aliases may have changed while the relay wasn't connected
            $this->requestSync($id);
        }
    }

    private function requestSync(string $id): void
    {
        $this->syncs[$id] ??= $this->loop->addTimer(self::SYNC_DELAY, function () use ($id): void {
            unset($this->syncs[$id]);
            $this->attempt(fn () => SyncDirectory::dispatch($id));
        });
    }

    /**
     * Queues a job. That fails while Redis can't be reached, which must not end the relay.
     *
     * The job is queued when what dispatch() returns is let go of, so that has to happen in here.
     *
     * @param  Closure(): mixed  $dispatch
     */
    private function attempt(Closure $dispatch): void
    {
        try {
            $pending = $dispatch();
            unset($pending);
        } catch (Throwable $e) {
            report($e);
            ($this->log)("A job could not be queued: {$e->getMessage()}");
        }
    }

    private function milliseconds(): int
    {
        return (int) (microtime(true) * 1000);
    }
}
