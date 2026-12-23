<?php

namespace Tests\Feature\Relay;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\EventLoop\TimerInterface;
use Tests\TestCase;

class RunRelayTest extends TestCase
{
    use RefreshDatabase;

    public function test_what_it_does_every_minute_does_not_end_it(): void
    {
        Exceptions::fake();
        config(['relay.listen' => '127.0.0.1:0']);

        $loop = $this->hurriedLoop();
        $original = Loop::get();
        Loop::set($loop);

        try {
            $loop->addTimer(0.3, $loop->stop(...));
            $this->artisan('console:relay')->assertSuccessful()->run();
        } finally {
            Loop::set($original);
        }

        Exceptions::assertNothingReported();
        $this->assertNotEmpty($loop->ran);
        $this->assertGreaterThan(1, min($loop->ran));
    }

    /**
     * An event loop whose periodic timers run every few milliseconds, and that counts how often each one finished.
     */
    private function hurriedLoop(): LoopInterface
    {
        return new class implements LoopInterface
        {
            /** @var list<int> */
            public array $ran = [];

            private StreamSelectLoop $loop;

            public function __construct()
            {
                $this->loop = new StreamSelectLoop;
            }

            public function addPeriodicTimer($interval, $callback): TimerInterface
            {
                $index = count($this->ran);
                $this->ran[] = 0;

                return $this->loop->addPeriodicTimer(0.01, function (TimerInterface $timer) use ($callback, $index): void {
                    $callback($timer);
                    $this->ran[$index]++;
                });
            }

            public function addTimer($interval, $callback): TimerInterface
            {
                return $this->loop->addTimer($interval, $callback);
            }

            public function cancelTimer(TimerInterface $timer): void
            {
                $this->loop->cancelTimer($timer);
            }

            public function futureTick($listener): void
            {
                $this->loop->futureTick($listener);
            }

            public function addReadStream($stream, $listener): void
            {
                $this->loop->addReadStream($stream, $listener);
            }

            public function addWriteStream($stream, $listener): void
            {
                $this->loop->addWriteStream($stream, $listener);
            }

            public function removeReadStream($stream): void
            {
                $this->loop->removeReadStream($stream);
            }

            public function removeWriteStream($stream): void
            {
                $this->loop->removeWriteStream($stream);
            }

            public function addSignal($signal, $listener): void
            {
                $this->loop->addSignal($signal, $listener);
            }

            public function removeSignal($signal, $listener): void
            {
                $this->loop->removeSignal($signal, $listener);
            }

            public function run(): void
            {
                $this->loop->run();
            }

            public function stop(): void
            {
                $this->loop->stop();
            }
        };
    }
}
