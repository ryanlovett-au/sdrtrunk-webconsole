<?php

namespace Tests\Feature\Relay;

use App\Enums\InstanceStatus;
use App\Jobs\RecordInstanceStatus;
use App\Jobs\SyncDirectory;
use App\Models\Instance;
use App\Relay\Relay;
use App\Sdrtrunk\Simulator;
use Closure;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Ratchet\Client\Connector;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use Tests\TestCase;

class RelayTest extends TestCase
{
    use RefreshDatabase;

    private LoopInterface $loop;

    private Simulator $simulator;

    private Relay $relay;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        $this->loop = new StreamSelectLoop;
        Loop::set($this->loop);
        $this->simulator = new Simulator($this->loop, '127.0.0.1:0');
        $this->relay = new Relay($this->loop, new Connector($this->loop), fn (string $line) => null);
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

    private function runUntil(Closure $condition): void
    {
        $timeout = $this->loop->addTimer(8, fn () => $this->loop->stop());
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
