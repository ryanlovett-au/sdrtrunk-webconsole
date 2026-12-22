<?php

namespace App\Relay;

use App\Models\Instance;
use App\Sdrtrunk\AudioPacket;
use App\Sdrtrunk\Call;
use Closure;
use SplObjectStorage;

/**
 * What is happening right now on every sdrtrunk, and who wants to know about it.
 *
 * Everything is in memory: nothing here uses the database or Redis.
 *
 * A call in the clear on a talkgroup that is normally encrypted raises a clear audio alert (clear_alert), see
 * {@see EncryptionHistory}.
 *
 * sdrtrunks with the same radio system listen to different sites of it. They share talkgroups, so a call that one of
 * them hears is for the talkgroups of all of them. A call that several of them hear is one call, played from one site at
 * a time.
 *
 * @phpstan-type CallView array{id: int, instance_id: string, instance_ids: list<string>, talkgroup_ids: list<string>, active: bool, encrypted: bool, started_at: int, duration_ms: int, frequency: int|null, to: array{value: int|null, ...}, ...}
 * @phpstan-type Source array{instance: string, call: Call}
 */
class Switchboard
{
    /** Ended calls that are kept for the activity log of a browser that connects later */
    public const int RECENT_CALLS = 200;

    /** Of one sdrtrunk. More than it can follow, so when there are more, it doesn't report how they end. */
    private const int MAX_ACTIVE_CALLS = 500;

    private const int MAX_CHANNELS = 200;

    /** Audio can still arrive for a moment after a call was reported to have ended */
    private const int ENDED_CALLS = 20;

    /** sdrtrunk updates an encrypted call about twice a second while it goes on, and treats it as over after this long */
    private const int ENCRYPTED_CALL_TIMEOUT_MS = 3000;

    /** A call that another site of the radio system reports is the same call when it starts within this time of it */
    private const int SHARED_CALL_WINDOW_MS = 2000;

    /** The audio of a call that several sites hear comes from another site once the one it came from is quiet this long */
    private const int AUDIO_SWITCH_MS = 500;

    /** Each packet of audio is this long */
    private const int PACKET_MS = 20;

    /** @var array<string, array{name: string, system: string, online: bool, channels: array<string, array<string, mixed>>}> */
    private array $instances = [];

    /** @var array<string, TalkgroupIndex> by instance id */
    private array $indexes = [];

    /** @var array<string, array<int, int>> ids of active calls, by instance id and sdrtrunk's call key */
    private array $activeIds = [];

    /** @var array<string, array<int, int>> ids of the calls that ended last, by instance id and sdrtrunk's call key */
    private array $endedIds = [];

    /** @var array<string, array<int, array{call: Call, heard: int}>> encrypted calls in progress and when they were last heard, by instance id and call key */
    private array $encrypted = [];

    /** @var array<int, array<string, Source>> what each site reports of a call, by call id and site. The first one leads. */
    private array $sources = [];

    /** @var array<int, array{source: string, until: int, heard: int}> the site the audio of a call comes from, where in the call it got to and when that site last sent some, by call id */
    private array $feeds = [];

    /** @var array<int, AudioBatch> audio that is waiting to be sent, by call id */
    private array $audio = [];

    /** @var array<int, CallView> active and recent calls by id, oldest first */
    private array $calls = [];

    /** @var SplObjectStorage<ConsoleClient, null> */
    private SplObjectStorage $clients;

    private int $lastCallId = 0;

    private bool $audioWanted = false;

    /** @var array<int, true> calls that raised a clear audio alert, by id */
    private array $clearAlerts = [];

    /** @var array<int, true> calls that the encryption history has, by id */
    private array $recorded = [];

    private readonly EncryptionHistory $encryption;

    /**
     * @param  Closure(bool): void|null  $onAudioWanted  told when the first listener arrives and the last one leaves
     */
    public function __construct(private readonly ?Closure $onAudioWanted = null, ?EncryptionHistory $encryption = null)
    {
        $this->clients = new SplObjectStorage;
        $this->encryption = $encryption ?? new EncryptionHistory;
    }

    public function encryption(): EncryptionHistory
    {
        return $this->encryption;
    }

    /*
     * From sdrtrunk
     */

    /**
     * @param  string|null  $system  the same for the sdrtrunks of a radio system, see {@see Instance::systemKey()}
     */
    public function setInstance(string $instanceId, string $name, ?string $system = null): void
    {
        $this->instances[$instanceId] = ['name' => $name, 'system' => $system ?? "instance:{$instanceId}"] + ($this->instances[$instanceId] ?? ['online' => false, 'channels' => []]);
        $this->broadcastInstance($instanceId);
    }

    public function removeInstance(string $instanceId): void
    {
        if (! isset($this->instances[$instanceId])) {
            return;
        }

        $this->endCalls($instanceId);
        unset($this->instances[$instanceId], $this->indexes[$instanceId], $this->activeIds[$instanceId], $this->endedIds[$instanceId], $this->encrypted[$instanceId]);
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
     * Handles a message of the events topic, of which only encrypted calls are used.
     *
     * @param  array<string, mixed>  $data
     * @param  int  $now  in milliseconds
     */
    public function eventData(string $instanceId, array $data, int $now): void
    {
        $call = is_array($data['event'] ?? null) ? Call::fromEncryptedEvent($data['event']) : null;

        if ($call === null || $this->isReported($instanceId, $call)) {
            return;
        }

        $endedId = $this->endedIds[$instanceId][$call->key] ?? null;

        if ($endedId !== null) {
            // Details are sometimes added after a call. It only goes on when it also got longer.
            if ($call->duration <= ($this->sources[$endedId][$this->source($instanceId, $call->key)]['call']->duration ?? PHP_INT_MAX)) {
                return;
            }

            unset($this->endedIds[$instanceId][$call->key]);
            $this->activeIds[$instanceId][$call->key] = $endedId;
        }

        $this->encrypted[$instanceId][$call->key] = ['call' => $call, 'heard' => $now];
        $this->updateCall($instanceId, $call);
    }

    public function hasEncryptedCalls(): bool
    {
        return $this->encrypted !== [];
    }

    /**
     * @param  int  $now  in milliseconds
     */
    public function endQuietEncryptedCalls(int $now): void
    {
        foreach ($this->encrypted as $instanceId => $calls) {
            foreach ($calls as $key => ['call' => $call, 'heard' => $heard]) {
                if ($now - $heard >= self::ENCRYPTED_CALL_TIMEOUT_MS) {
                    $this->forgetEncrypted($instanceId, $key);
                    $this->updateCall($instanceId, $call->ended());
                }
            }
        }
    }

    /**
     * Takes a packet of audio, which leaves with the next {@see sendAudio()}.
     *
     * @param  int|null  $now  in milliseconds
     */
    public function audioPacket(string $instanceId, AudioPacket $packet, ?int $now = null): void
    {
        $id = $this->activeIds[$instanceId][$packet->callKey] ?? $this->endedIds[$instanceId][$packet->callKey] ?? null;

        if ($id === null || ! $this->isPlayed($id, $instanceId, $packet, $now ?? intdiv(hrtime(true), 1_000_000))) {
            return;
        }

        $batch = $this->audio[$id] ??= new AudioBatch($id, $packet->sequence);

        if (! $batch->add($packet->sequence, $packet->data)) {
            $this->sendBatch($id, $batch);
            $this->audio[$id] = new AudioBatch($id, $packet->sequence);
            $this->audio[$id]->add($packet->sequence, $packet->data);
        }
    }

    /**
     * Sends the audio that has collected.
     */
    public function sendAudio(): void
    {
        foreach ($this->audio as $id => $batch) {
            $this->sendBatch($id, $batch);
        }

        $this->audio = [];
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
                $this->instances[$instanceId]['channels'] = array_slice(array_combine(array_column($statuses, 'key'), array_map($this->channel(...), $statuses)), 0, self::MAX_CHANNELS, true);
                $this->broadcastInstance($instanceId);
                break;

            case 'channel.status':
                $status = $data['status'];

                if (! isset($this->instances[$instanceId]['channels'][$status['key']]) && count($this->instances[$instanceId]['channels']) >= self::MAX_CHANNELS) {
                    break;
                }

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
        $this->checkAudioWanted();
    }

    /**
     * Sets what a browser wants to receive, and sends it the calls it now wants. When only the choice of audio changed,
     * it already has those.
     *
     * @param  array<string, bool>  $talkgroups  whether to send audio, by talkgroup id
     */
    public function subscribe(ConsoleClient $client, array $talkgroups, bool $allCalls): void
    {
        $sameCalls = $client->subscribed && $client->allCalls === $allCalls && array_keys($client->talkgroups) === array_keys($talkgroups);

        $client->talkgroups = $talkgroups;
        $client->allCalls = $allCalls;
        $client->subscribed = true;
        $this->checkAudioWanted();

        if ($sameCalls) {
            return;
        }

        $calls = array_values(array_filter($this->calls, fn (array $call): bool => $client->wants($call['talkgroup_ids'])));
        $client->knownCalls = array_fill_keys(array_column(array_filter($calls, fn (array $call): bool => $call['active']), 'id'), true);

        $client->send($this->encode(['type' => 'calls', 'calls' => $calls]));
    }

    public function isAudioWanted(): bool
    {
        return $this->audioWanted;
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
        if (! $call->isFromEvent() && ! isset($this->activeIds[$instanceId][$call->key])) {
            $this->replaceEncrypted($instanceId, $call);
        }

        if (! isset($this->activeIds[$instanceId][$call->key]) && count($this->activeIds[$instanceId] ?? []) >= self::MAX_ACTIVE_CALLS) {
            $oldest = (int) array_key_first($this->activeIds[$instanceId]);

            if (isset($this->encrypted[$instanceId][$oldest])) {
                $this->forgetEncrypted($instanceId, $oldest);
            }

            $this->removeCall($instanceId, $oldest);
        }

        $id = $this->activeIds[$instanceId][$call->key] ??= $this->sharedCall($instanceId, $call) ?? ++$this->lastCallId;
        $this->sources[$id][$this->source($instanceId, $call->key)] = ['instance' => $instanceId, 'call' => $call];

        if (! $call->active) {
            unset($this->activeIds[$instanceId][$call->key]);
            $this->endedIds[$instanceId] = array_slice($this->endedIds[$instanceId] ?? [], 1 - self::ENDED_CALLS, null, true) + [$call->key => $id];
        }

        $this->refresh($id, record: true);
        $this->forgetOldCalls();
    }

    /**
     * Makes the call as browsers see it again from what the sites report, and sends it when it changed.
     *
     * @param  bool  $record  whether a call that ended tells the encryption history about its talkgroups
     */
    private function refresh(int $id, bool $record): void
    {
        $sources = $this->sources[$id] ?? [];

        if ($sources === []) {
            return;
        }

        $view = $this->view($id, $sources);

        // sdrtrunk only reports a call in the clear when there is audio to play
        if ($view['active'] && ! $view['encrypted'] && ! isset($this->calls[$id]) && array_any($view['talkgroup_ids'], $this->encryption->isNormallyEncrypted(...))) {
            $this->clearAlerts[$id] = true;
        }

        if ($record && ! $view['active'] && ! isset($this->recorded[$id])) {
            $this->recorded[$id] = true;
            array_map(fn (string $talkgroupId) => $this->encryption->record($talkgroupId, $view['encrypted']), $view['talkgroup_ids']);
        }

        $view['clear_alert'] = isset($this->clearAlerts[$id]);

        if (($this->calls[$id] ?? null) === $view) {
            // Another site reported what was already known
            return;
        }

        $this->calls[$id] = $view;
        $this->publish($view);
    }

    /**
     * The call that another site of the radio system already reported, when this is the same call.
     *
     * On one radio system a talkgroup has one call at a time, so it is the same call when it is to the same talkgroup at
     * the same time. A site that is slower to report it, or that joins it late, can start it a little before or after.
     */
    private function sharedCall(string $instanceId, Call $call): ?int
    {
        $system = $this->instances[$instanceId]['system'] ?? null;

        if ($system === null || $call->toValue === null) {
            return null;
        }

        $shared = null;
        $closest = PHP_INT_MAX;

        foreach ($this->sources as $id => $sources) {
            $lead = reset($sources);
            $view = $this->calls[$id] ?? null;

            if ($lead === false || $view === null
                || ($this->instances[$lead['instance']]['system'] ?? null) !== $system
                || in_array($instanceId, array_column($sources, 'instance'), true)
                || ! $this->isSameCall($lead['call'], $call)) {
                continue;
            }

            $start = $view['started_at'];
            $end = $start + $view['duration_ms'];

            if ($call->startedAt < $start - self::SHARED_CALL_WINDOW_MS || (! $view['active'] && $call->startedAt > $end + self::SHARED_CALL_WINDOW_MS)) {
                continue;
            }

            if (abs($call->startedAt - $start) < $closest) {
                $closest = abs($call->startedAt - $start);
                $shared = $id;
            }
        }

        return $shared;
    }

    private function isSameCall(Call $a, Call $b): bool
    {
        return $a->protocol === $b->protocol
            && $a->toTalkgroup === $b->toTalkgroup
            && $a->toValue === $b->toValue
            && $a->toFullyQualified === $b->toFullyQualified
            // Unknown at one site until it hears who talks
            && ($a->fromValue === null || $b->fromValue === null || $a->fromValue === $b->fromValue);
    }

    /**
     * Whether a packet of audio is played. The audio of a call that several sites hear comes from one of them. When that
     * one goes quiet, another takes over from where the audio got to, so that what was already played isn't repeated.
     *
     * @param  int  $now  in milliseconds
     */
    private function isPlayed(int $id, string $instanceId, AudioPacket $packet, int $now): bool
    {
        $source = $this->source($instanceId, $packet->callKey);
        $call = $this->sources[$id][$source]['call'] ?? null;

        if ($call === null) {
            return false;
        }

        // Where in the call it is, by the clock of the sdrtrunk that heard it
        $at = $call->startedAt + $packet->sequence * self::PACKET_MS;
        $feed = $this->feeds[$id] ?? null;

        if ($feed !== null && $feed['source'] !== $source
            && ($now - $feed['heard'] < self::AUDIO_SWITCH_MS || $at < $feed['until'] - intdiv(self::PACKET_MS, 2))) {
            return false;
        }

        $this->feeds[$id] = ['source' => $source, 'until' => max($feed['until'] ?? 0, $at + self::PACKET_MS), 'heard' => $now];

        return true;
    }

    private function source(string $instanceId, int $key): string
    {
        return "{$instanceId}/{$key}";
    }

    /**
     * The talkgroups of a call that a site reported, from the directories of every sdrtrunk of the radio system. Those
     * of the site come first, then for each talkgroup that was called or patched, those of the other sites.
     *
     * @return list<string> talkgroup ids
     */
    private function matchTalkgroups(string $instanceId, Call $call): array
    {
        $system = $this->instances[$instanceId]['system'] ?? null;
        $ids = [($this->indexes[$instanceId] ?? new TalkgroupIndex)->matchEach($call)];

        foreach ($this->indexes as $otherId => $index) {
            if ($otherId !== $instanceId && $system !== null && ($this->instances[$otherId]['system'] ?? null) === $system) {
                $ids[] = $index->matchEach($call, anyList: true);
            }
        }

        // By the talkgroup that was called, then by each that was patched to it
        $ordered = count($ids) === 1 ? $ids[0] : array_merge(...array_map(null, ...$ids));

        return array_values(array_unique(array_filter($ordered)));
    }

    /**
     * Whether sdrtrunk also reports an encrypted call as a call, which it does on some systems.
     */
    private function isReported(string $instanceId, Call $encrypted): bool
    {
        return array_any(
            ($this->activeIds[$instanceId] ?? []) + ($this->endedIds[$instanceId] ?? []),
            function (int $id, int $key) use ($instanceId, $encrypted): bool {
                $call = $this->sources[$id][$this->source($instanceId, $key)]['call'] ?? null;

                return $key > 0 && $call !== null
                    && $call->frequency === $encrypted->frequency
                    && $call->toValue === $encrypted->toValue
                    && ($call->active || $encrypted->startedAt <= $call->startedAt + $call->duration);
            },
        );
    }

    /**
     * Takes back the encrypted call that sdrtrunk now reports as a call.
     */
    private function replaceEncrypted(string $instanceId, Call $call): void
    {
        foreach ($this->encrypted[$instanceId] ?? [] as $key => ['call' => $encrypted]) {
            if ($encrypted->frequency === $call->frequency && $encrypted->toValue === $call->toValue) {
                $this->forgetEncrypted($instanceId, $key);
                $this->removeCall($instanceId, $key);
            }
        }
    }

    private function forgetEncrypted(string $instanceId, int $key): void
    {
        unset($this->encrypted[$instanceId][$key]);

        if ($this->encrypted[$instanceId] === []) {
            unset($this->encrypted[$instanceId]);
        }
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

        unset($this->activeIds[$instanceId][$key], $this->sources[$id][$this->source($instanceId, $key)]);

        if (($this->sources[$id] ?? []) !== []) {
            // Other sites still report it
            $this->refresh($id, record: false);

            return;
        }

        unset($this->sources[$id], $this->feeds[$id], $this->calls[$id], $this->clearAlerts[$id], $this->recorded[$id]);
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
        foreach ($this->activeIds[$instanceId] ?? [] as $key => $id) {
            $source = $this->source($instanceId, $key);

            if (isset($this->sources[$id][$source])) {
                $this->sources[$id][$source]['call'] = $this->sources[$id][$source]['call']->ended();
                // Other sites can still be hearing it
                $this->refresh($id, record: false);
            }
        }

        // The same keys may come back for other calls
        $this->activeIds[$instanceId] = $this->endedIds[$instanceId] = [];
        unset($this->encrypted[$instanceId]);
    }

    private function sendBatch(int $id, AudioBatch $batch): void
    {
        $talkgroups = $this->calls[$id]['talkgroup_ids'] ?? [];
        $message = null;

        foreach ($this->clients() as $client) {
            if ($client->hears($talkgroups)) {
                $client->sendAudio($message ??= $batch->encode());
            }
        }
    }

    private function checkAudioWanted(): void
    {
        $wanted = array_any($this->clients(), fn (ConsoleClient $client): bool => $client->hearsAnything());

        if ($wanted !== $this->audioWanted) {
            $this->audioWanted = $wanted;

            if ($this->onAudioWanted !== null) {
                ($this->onAudioWanted)($wanted);
            }
        }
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
                unset($this->calls[$id], $this->sources[$id], $this->feeds[$id], $this->clearAlerts[$id], $this->recorded[$id]);
                $excess--;
            }
        }
    }

    /**
     * A call as browsers receive it, from what each site reported of it. The site that reported it first leads.
     *
     * @param  non-empty-array<string, Source>  $sources
     * @return CallView
     */
    private function view(int $id, array $sources): array
    {
        $lead = reset($sources);
        $call = $lead['call'];
        $calls = array_column($sources, 'call');
        $start = min(array_map(fn (Call $call): int => $call->startedAt, $calls));
        $end = max(array_map(fn (Call $call): int => $call->startedAt + $call->duration, $calls));
        // Who talks can be known at one site before the others
        $from = array_find($calls, fn (Call $call): bool => $call->fromValue !== null) ?? $call;

        return [
            'id' => $id,
            'instance_id' => $lead['instance'],
            'instance_ids' => array_values(array_unique(array_column($sources, 'instance'))),
            'talkgroup_ids' => array_values(array_unique(array_merge(...array_map(
                fn (array $source): array => $this->matchTalkgroups($source['instance'], $source['call']),
                array_values($sources),
            )))),
            'active' => array_any($calls, fn (Call $call): bool => $call->active),
            'started_at' => $start,
            'duration_ms' => $end - $start,
            'encrypted' => $call->encrypted,
            'to' => ['value' => $call->toValue, 'label' => $call->toLabel, 'alias' => $call->toAlias],
            'patched' => array_column($call->patched, 'value'),
            'from' => ['value' => $from->fromValue, 'label' => $from->fromLabel, 'alias' => $from->fromAlias ?? $from->talkerAlias],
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
            'key' => Call::text($status['key']),
            'name' => Call::text($status['channelName'] ?? null),
            'system' => Call::text($status['system'] ?? null),
            'site' => Call::text($status['site'] ?? null),
            'frequency' => is_int($status['frequency'] ?? null) ? $status['frequency'] : null,
            'decoder' => Call::text($status['decoder'] ?? null),
            'state' => Call::text($status['state'] ?? null),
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
