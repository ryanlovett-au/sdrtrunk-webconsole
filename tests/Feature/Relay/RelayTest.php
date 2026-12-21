<?php

namespace Tests\Feature\Relay;

use App\Enums\InstanceStatus;
use App\Jobs\RecordInstanceStatus;
use App\Jobs\SyncDirectory;
use App\Models\Instance;
use App\Models\Talkgroup;
use App\Relay\ConsoleClient;
use App\Relay\Relay;
use App\Relay\Switchboard;
use App\Sdrtrunk\Simulator;
use Closure;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Ratchet\Client\Connector;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use Tests\Fixtures\FakeConnection;
use Tests\TestCase;

class RelayTest extends TestCase
{
    use RefreshDatabase;

    private LoopInterface $loop;

    private Simulator $simulator;

    private Relay $relay;

    private Switchboard $switchboard;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        $this->loop = new StreamSelectLoop;
        Loop::set($this->loop);
        $this->simulator = new Simulator($this->loop, '127.0.0.1:0');
        $this->relay = new Relay($this->loop, new Connector($this->loop), fn (string $line) => null);
        $this->switchboard = $this->relay->switchboard();
    }

    protected function tearDown(): void
    {
        $this->relay->stop();
        $this->simulator->close();

        parent::tearDown();
    }

    public function test_it_connects_and_syncs_the_directory(): void
    {
        $instance = $this->createInstance();

        $this->relay->reload();
        $this->runUntil(fn (): bool => $this->syncs() === 1);

        $this->assertSame([InstanceStatus::Online], $this->statusesOf($instance));
        Bus::assertDispatched(SyncDirectory::class, fn (SyncDirectory $job): bool => $job->instanceId === $instance->id);
    }

    public function test_alias_changes_sync_the_directory_once(): void
    {
        $instance = $this->createInstance();
        $this->relay->reload();
        $this->runUntil(fn (): bool => $this->syncs() === 1);

        // The job holds a lock until a worker starts it, which the faked bus never does
        app(UniqueLock::class)->release(new SyncDirectory($instance->id));

        $this->simulator->setAliases([]);
        $this->simulator->setAliases([]);
        $this->runUntil(fn (): bool => $this->syncs() > 1);
        $this->runFor(0.5);

        $this->assertSame(2, $this->syncs());
    }

    public function test_calls_reach_a_browser_with_their_talkgroup(): void
    {
        $instance = $this->createInstance();
        $talkgroup = Talkgroup::factory()->for($instance)->create([
            'alias_list' => 'Demo County',
            'identifiers' => [['type' => 'talkgroup', 'protocol' => 'NBFM', 'value' => 101]],
        ]);
        $instance->forceFill(['directory_synced_at' => now()])->save();

        $connection = new FakeConnection;
        $this->switchboard->addClient($client = new ConsoleClient(1, $connection));
        $this->switchboard->subscribe($client, [$talkgroup->id => true], false);

        $this->relay->reload();
        $this->runUntil(fn (): bool => $connection->messages('call') !== []);

        $call = $connection->messages('call')[0]['call'];
        $this->assertSame([$talkgroup->id], $call['talkgroup_ids']);
        $this->assertSame(155025000, $call['frequency']);
        $this->assertSame('Fire', last($connection->messages('instance'))['instance']['channels'][0]['name']);
    }

    public function test_encrypted_calls_reach_a_browser_and_end(): void
    {
        $this->createInstance();
        $connection = new FakeConnection;
        $this->switchboard->addClient($client = new ConsoleClient(1, $connection));
        $this->switchboard->subscribe($client, [], true);
        $encrypted = fn (bool $active): bool => array_any($connection->messages('call'), fn (array $message): bool => $message['call']['encrypted'] && $message['call']['active'] === $active);

        $this->relay->reload();
        $this->runUntil(fn (): bool => $encrypted(true), 12);
        $this->runUntil(fn (): bool => $encrypted(false), 12);
    }

    public function test_audio_reaches_only_those_who_listen(): void
    {
        $instance = $this->createInstance();
        $talkgroup = Talkgroup::factory()->for($instance)->create([
            'alias_list' => 'Demo County',
            'identifiers' => [['type' => 'talkgroup', 'protocol' => 'NBFM', 'value' => 101]],
        ]);
        $instance->forceFill(['directory_synced_at' => now()])->save();

        [$listening, $muted] = [new FakeConnection, new FakeConnection];

        foreach ([[$listening, true], [$muted, false]] as [$connection, $audio]) {
            $this->switchboard->addClient($client = new ConsoleClient(1, $connection));
            $this->switchboard->subscribe($client, [$talkgroup->id => $audio], false);
        }

        $this->relay->reload();
        $this->runUntil(fn (): bool => count($listening->binary) >= 3);

        $this->assertSame([], $muted->binary);

        // A call's audio arrives complete and in order, as the recording has it
        $recorded = collect(json_decode((string) file_get_contents(resource_path('simulator/recording.json')), true)['frames'])
            ->filter(fn (array $frame): bool => isset($frame['packet']) && $frame['callKey'] === 1)->pluck('packet')->map(base64_decode(...))->values()->all();
        $received = [];

        foreach ($listening->binary as $message) {
            ['type' => $type, 'call' => $call, 'sequence' => $sequence, 'count' => $count] = unpack('Ctype/Ncall/nsequence/Ccount', $message);
            $this->assertSame([1, $listening->messages('call')[0]['call']['id'], count($received)], [$type, $call, $sequence]);

            for ($offset = 8; $count > 0; $count--) {
                $length = unpack('n', $message, $offset)[1];
                $received[] = substr($message, $offset + 2, $length);
                $offset += 2 + $length;
            }

            $this->assertSame(strlen($message), $offset);
        }

        $this->assertSame(array_slice($recorded, 0, count($received)), $received);
        $this->assertLessThan(count($received), count($listening->binary), 'Packets are sent together');
    }

    public function test_audio_is_only_asked_for_while_someone_listens(): void
    {
        $instance = $this->createInstance();
        $this->relay->reload();
        $this->runUntil(fn (): bool => $this->statusesOf($instance) !== []);
        $this->runFor(0.1);
        $this->assertFalse($this->simulator->isSubscribed('audio.live'));

        $this->switchboard->addClient($client = new ConsoleClient(1, new FakeConnection));
        $this->switchboard->subscribe($client, ['any' => true], false);
        $this->runUntil(fn (): bool => $this->simulator->isSubscribed('audio.live'));

        $this->switchboard->removeClient($client);
        $this->runUntil(fn (): bool => ! $this->simulator->isSubscribed('audio.live'));
    }

    public function test_reload_only_replaces_connections_that_changed(): void
    {
        $instance = $this->createInstance();
        $this->relay->reload();
        $this->runUntil(fn (): bool => $this->statusesOf($instance) !== []);

        $instance->update(['name' => 'Renamed']);
        $this->relay->reload();
        $this->runFor(0.2);
        $this->assertCount(1, $this->statusesOf($instance));

        $instance->update(['api_token' => 'wrong']);
        $this->relay->reload();
        $this->runUntil(fn (): bool => count($this->statusesOf($instance)) === 3);
        $this->assertSame([InstanceStatus::Online, InstanceStatus::Offline, InstanceStatus::Rejected], $this->statusesOf($instance));
    }

    public function test_disabled_and_deleted_instances_are_disconnected(): void
    {
        [$disabled, $deleted] = [$this->createInstance(), $this->createInstance()];
        $this->relay->reload();
        $this->runUntil(fn (): bool => $this->statusesOf($disabled) !== [] && $this->statusesOf($deleted) !== []);

        $disabled->update(['enabled' => false]);
        $deleted->delete();
        $this->relay->reload();
        $this->runFor(0.2);

        $this->assertSame([InstanceStatus::Online, InstanceStatus::Offline], $this->statusesOf($disabled));
        $this->assertSame([InstanceStatus::Online, InstanceStatus::Offline], $this->statusesOf($deleted));
    }

    private function createInstance(): Instance
    {
        return Instance::factory()->create(['url' => $this->simulator->url(), 'api_token' => Simulator::TOKEN]);
    }

    private function syncs(): int
    {
        return Bus::dispatched(SyncDirectory::class)->count();
    }

    /**
     * @return list<InstanceStatus>
     */
    private function statusesOf(Instance $instance): array
    {
        return Bus::dispatched(RecordInstanceStatus::class)
            ->filter(fn (RecordInstanceStatus $job): bool => $job->instanceId === $instance->id)
            ->map(fn (RecordInstanceStatus $job): InstanceStatus => $job->status)
            ->values()->all();
    }

    private function runUntil(Closure $condition, int $seconds = 8): void
    {
        $timeout = $this->loop->addTimer($seconds, fn () => $this->loop->stop());
        $check = $this->loop->addPeriodicTimer(0.01, fn () => $condition() && $this->loop->stop() === null);
        $this->loop->run();
        $this->loop->cancelTimer($timeout);
        $this->loop->cancelTimer($check);

        $this->assertTrue($condition(), 'Timed out');
    }

    private function runFor(float $seconds): void
    {
        $this->loop->addTimer($seconds, fn () => $this->loop->stop());
        $this->loop->run();
    }
}
