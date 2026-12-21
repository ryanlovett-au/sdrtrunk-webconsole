<?php

namespace App\Relay;

use App\Sdrtrunk\Call;
use SplObjectStorage;

/**
 * What is happening right now on every sdrtrunk, and who wants to know about it.
 *
 * Everything is in memory: nothing here uses the database or Redis.
 *
 * @phpstan-type CallView array{id: int, instance_id: string, talkgroup_ids: list<string>, active: bool, ...}
 */
class Switchboard
{
    /** Ended calls that are kept for the activity log of a browser that connects later */
    public const int RECENT_CALLS = 200;

    /** @var array<string, array{name: string, online: bool, channels: array<string, array<string, mixed>>}> */
    private array $instances = [];

    /** @var array<string, TalkgroupIndex> by instance id */
    private array $indexes = [];

    /** @var array<string, array<int, int>> ids of active calls, by instance id and sdrtrunk's call key */
    private array $activeIds = [];

    /** @var array<int, CallView> active and recent calls by id, oldest first */
    private array $calls = [];

    /** @var SplObjectStorage<ConsoleClient, null> */
    private SplObjectStorage $clients;

    private int $lastCallId = 0;

    public function __construct()
    {
        $this->clients = new SplObjectStorage;
    }

    /*
     * From sdrtrunk
     */

    public function setInstance(string $instanceId, string $name): void
    {
        $this->instances[$instanceId] = ['name' => $name] + ($this->instances[$instanceId] ?? ['online' => false, 'channels' => []]);
        $this->broadcastInstance($instanceId);
    }

    public function removeInstance(string $instanceId): void
    {
        if (! isset($this->instances[$instanceId])) {
            return;
        }

        $this->endCalls($instanceId);
        unset($this->instances[$instanceId], $this->indexes[$instanceId], $this->activeIds[$instanceId]);
        $this->broadcast(['type' => 'instance_removed', 'instance_id' => $instanceId]);
    }

    public function setOnline(string $instanceId, bool $online): void
    {
        if (! isset($this->instances[$instanceId]) || $this->instances[$instanceId]['online'] === $online) {
            return;
        }

        $this->instances[$instanceId]['online'] = $online;

        if (! $online) {
            // How these calls end will never be heard
            $this->endCalls($instanceId);
            $this->instances[$instanceId]['channels'] = [];
        }

        $this->broadcastInstance($instanceId);
    }

    public function setIndex(string $instanceId, TalkgroupIndex $index): void
    {
        $this->indexes[$instanceId] = $index;
        $this->broadcast(['type' => 'directory_changed', 'instance_id' => $instanceId]);
    }

    /**
     * Handles a message of the calls topic.
     *
     * @param  array<string, mixed>  $data
     */
    public function callData(string $instanceId, array $data): void
    {
        switch ($data['type'] ?? null) {
            case 'call.snapshot':
                // Sent on connecting. sdrtrunk may have restarted, so earlier calls are not the same ones.
                $this->endCalls($instanceId);
                array_map(fn (array $call) => $this->updateCall($instanceId, Call::fromArray($call)), $data['calls'] ?? []);
                break;

            case 'call.started':
            case 'call.updated':
            case 'call.ended':
                $this->updateCall($instanceId, Call::fromArray($data['call']));
                break;

            case 'call.removed':
                $this->removeCall($instanceId, (int) $data['callKey']);
                break;
        }
    }

    /**
     * Handles a message of the channels.status topic.
     *
     * @param  array<string, mixed>  $data
     */
    public function channelData(string $instanceId, array $data): void
    {
        if (! isset($this->instances[$instanceId])) {
            return;
        }

        switch ($data['type'] ?? null) {
            case 'snapshot':
                $statuses = array_filter($data['statuses'] ?? [], $this->isMainChannel(...));
                $this->instances[$instanceId]['channels'] = array_combine(array_column($statuses, 'key'), array_map($this->channel(...), $statuses));
                $this->broadcastInstance($instanceId);
                break;

            case 'channel.status':
                $status = $data['status'];

                if ($this->isMainChannel($status) && ($this->instances[$instanceId]['channels'][$status['key']] ?? null) !== $this->channel($status)) {
                    $this->instances[$instanceId]['channels'][$status['key']] = $this->channel($status);
                    $this->broadcastInstance($instanceId);
                }
                break;

            case 'channel.removed':
                if (isset($this->instances[$instanceId]['channels'][$data['key']])) {
                    unset($this->instances[$instanceId]['channels'][$data['key']]);
                    $this->broadcastInstance($instanceId);
                }
                break;
        }
    }

    /*
     * From browsers
     */

    public function addClient(ConsoleClient $client): void
    {
        $this->clients->attach($client);

        $client->send($this->encode([
            'type' => 'ready',
            'instances' => array_map($this->instance(...), array_keys($this->instances)),
        ]));
    }

    public function removeClient(ConsoleClient $client): void
    {
        $this->clients->detach($client);
    }

    /**
     * Sets what a browser wants to receive, and sends it the calls it now wants.
     *
     * @param  array<string, bool>  $talkgroups  whether to send audio, by talkgroup id
     */
    public function subscribe(ConsoleClient $client, array $talkgroups, bool $allCalls): void
    {
        $client->talkgroups = $talkgroups;
        $client->allCalls = $allCalls;
        $client->subscribed = true;

        $calls = array_values(array_filter($this->calls, fn (array $call): bool => $client->wants($call['talkgroup_ids'])));
        $client->knownCalls = array_fill_keys(array_column(array_filter($calls, fn (array $call): bool => $call['active']), 'id'), true);

        $client->send($this->encode(['type' => 'calls', 'calls' => $calls]));
    }

    /**
     * @return list<ConsoleClient>
     */
    public function clients(): array
    {
        return iterator_to_array($this->clients, false);
    }

    private function updateCall(string $instanceId, Call $call): void
    {
        $id = $this->activeIds[$instanceId][$call->key] ??= ++$this->lastCallId;
        $view = $this->view($id, $instanceId, $call);
        $this->calls[$id] = $view;

        if (! $call->active) {
            unset($this->activeIds[$instanceId][$call->key]);
        }

        $this->publish($view);
        $this->forgetOldCalls();
    }

    /**
     * sdrtrunk stopped reporting a call that hasn't ended, for example because it is a duplicate of another.
     */
    private function removeCall(string $instanceId, int $key): void
    {
        $id = $this->activeIds[$instanceId][$key] ?? null;

        if ($id === null) {
            return;
        }

        unset($this->activeIds[$instanceId][$key], $this->calls[$id]);
        $message = $this->encode(['type' => 'call_removed', 'id' => $id]);

        foreach ($this->clients() as $client) {
            if (isset($client->knownCalls[$id])) {
                unset($client->knownCalls[$id]);
                $client->send($message);
            }
        }
    }

    private function endCalls(string $instanceId): void
    {
        foreach ($this->activeIds[$instanceId] ?? [] as $id) {
            if (isset($this->calls[$id])) {
                $call = $this->calls[$id];
                $call['active'] = false;
                $this->calls[$id] = $call;
                $this->publish($call);
            }
        }

        $this->activeIds[$instanceId] = [];
    }

    /**
     * Sends a call to the browsers that want it.
     *
     * @param  CallView  $call
     */
    private function publish(array $call): void
    {
        $id = $call['id'];
        $message = null;
        $removed = null;

        foreach ($this->clients() as $client) {
            if ($client->wants($call['talkgroup_ids'])) {
                $client->send($message ??= $this->encode(['type' => 'call', 'call' => $call]));

                if ($call['active']) {
                    $client->knownCalls[$id] = true;
                } else {
                    unset($client->knownCalls[$id]);
                }
            } elseif (isset($client->knownCalls[$id])) {
                // The call turned out to be for another talkgroup
                unset($client->knownCalls[$id]);
                $client->send($removed ??= $this->encode(['type' => 'call_removed', 'id' => $id]));
            }
        }
    }

    private function forgetOldCalls(): void
    {
        $excess = count($this->calls) - self::RECENT_CALLS;

        foreach ($this->calls as $id => $call) {
            if ($excess <= 0) {
                return;
            }

            if (! $call['active']) {
                unset($this->calls[$id]);
                $excess--;
            }
        }
    }

    /**
     * A call as browsers receive it.
     *
     * @return CallView
     */
    private function view(int $id, string $instanceId, Call $call): array
    {
        return [
            'id' => $id,
            'instance_id' => $instanceId,
            'talkgroup_ids' => ($this->indexes[$instanceId] ?? new TalkgroupIndex)->match($call),
            'active' => $call->active,
            'started_at' => $call->startedAt,
            'duration_ms' => $call->duration,
            'encrypted' => $call->encrypted,
            'to' => ['value' => $call->toValue, 'label' => $call->toLabel, 'alias' => $call->toAlias],
            'patched' => array_column($call->patched, 'value'),
            'from' => ['value' => $call->fromValue, 'label' => $call->fromLabel, 'alias' => $call->fromAlias ?? $call->talkerAlias],
            'protocol' => $call->protocol,
            'system' => $call->system,
            'site' => $call->site,
            'frequency' => $call->frequency,
        ];
    }

    /**
     * Channels that were set up in sdrtrunk, as opposed to the traffic channels it opens for each call.
     *
     * @param  array<string, mixed>  $status
     */
    private function isMainChannel(array $status): bool
    {
        return ($status['channelType'] ?? null) === 'STANDARD';
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    private function channel(array $status): array
    {
        return [
            'key' => $status['key'],
            'name' => $status['channelName'] ?? null,
            'system' => $status['system'] ?? null,
            'site' => $status['site'] ?? null,
            'frequency' => $status['frequency'] ?? null,
            'decoder' => $status['decoder'] ?? null,
            'state' => $status['state'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function instance(string $instanceId): array
    {
        return ['id' => $instanceId, 'channels' => array_values($this->instances[$instanceId]['channels'])] + $this->instances[$instanceId];
    }

    private function broadcastInstance(string $instanceId): void
    {
        $this->broadcast(['type' => 'instance', 'instance' => $this->instance($instanceId)]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function broadcast(array $message): void
    {
        $json = $this->encode($message);

        foreach ($this->clients() as $client) {
            $client->send($json);
        }
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function encode(array $message): string
    {
        return json_encode($message, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
