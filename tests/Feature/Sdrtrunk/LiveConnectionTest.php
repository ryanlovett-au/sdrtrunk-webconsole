<?php

namespace Tests\Feature\Sdrtrunk;

use App\Enums\InstanceStatus;
use App\Sdrtrunk\GuardedConnector;
use App\Sdrtrunk\LiveConnection;
use App\Sdrtrunk\Simulator;
use Closure;
use PHPUnit\Framework\Attributes\TestWith;
use Ratchet\Client\Connector;
use Ratchet\RFC6455\Messaging\Frame;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Socket\ConnectionInterface;
use React\Socket\Connector as SocketConnector;
use React\Socket\SocketServer;
use Tests\TestCase;

/**
 * Runs a real connection to the simulator, on one event loop.
 */
class LiveConnectionTest extends TestCase
{
    private LoopInterface $loop;

    private Simulator $simulator;

    /** @var list<array{InstanceStatus, ?string}> */
    private array $statuses = [];

    /** @var list<array{string, array<string, mixed>}> */
    private array $received = [];

    /** @var list<string> */
    private array $frames = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->loop = new StreamSelectLoop;
        Loop::set($this->loop);
        $this->simulator = new Simulator($this->loop, '127.0.0.1:0');
    }

    protected function tearDown(): void
    {
        $this->simulator->close();

        parent::tearDown();
    }

    public function test_calls_and_audio_arrive(): void
    {
        $connection = $this->connect(['calls', 'audio.live']);

        $this->runUntil(fn (): bool => count($this->frames) >= 10);
        $connection->stop();

        $this->assertSame([[InstanceStatus::Online, null]], $this->statuses);
        $this->assertContains('call.snapshot', $this->types('calls'));
        $this->assertContains('call.started', $this->types('calls'));
        $this->assertContains('audio.start', $this->types('audio.live'));

        $header = unpack('Cversion/Ckind/vreserved/Vsub/PcallKey/Vsequence', $this->frames[0]);
        $this->assertSame(['version' => 1, 'kind' => 2, 'reserved' => 0, 'sub' => 2, 'callKey' => 1, 'sequence' => 0], $header);
        $this->assertGreaterThan(20, strlen($this->frames[0]));
    }

    public function test_it_reconnects_after_losing_the_connection(): void
    {
        $connection = $this->connect(['calls']);
        $this->runUntil(fn (): bool => $this->types('calls') !== []);

        $this->simulator->disconnectClients(4008);
        $this->runUntil(fn (): bool => count($this->statuses) === 3);
        $connection->stop();

        $this->assertSame(
            [InstanceStatus::Online, InstanceStatus::Offline, InstanceStatus::Online],
            array_column($this->statuses, 0),
        );
    }

    public function test_a_wrong_token_is_rejected(): void
    {
        $connection = $this->connect(['calls'], 'wrong');
        $this->runUntil(fn (): bool => $this->statuses !== []);
        $connection->stop();

        $this->assertSame(InstanceStatus::Rejected, $this->statuses[0][0]);
        $this->assertStringContainsString('refused the API token', (string) $this->statuses[0][1]);
    }

    public function test_a_token_revoked_while_connected_is_rejected(): void
    {
        $connection = $this->connect(['calls']);
        $this->runUntil(fn (): bool => $this->types('calls') !== []);

        $this->simulator->disconnectClients(4001);
        $this->runUntil(fn (): bool => count($this->statuses) === 2);
        $connection->stop();

        $this->assertSame(InstanceStatus::Rejected, $this->statuses[1][0]);
    }

    public function test_an_unreachable_address_is_offline(): void
    {
        $connection = $this->connect(['calls'], url: 'http://127.0.0.1:1');
        $this->runUntil(fn (): bool => $this->statuses !== []);
        $connection->stop();

        $this->assertSame([InstanceStatus::Offline, 'No answer from http://127.0.0.1:1.'], $this->statuses[0]);
    }

    public function test_nothing_is_reported_after_stopping(): void
    {
        $connection = $this->connect(['calls']);
        $this->runUntil(fn (): bool => $this->types('calls') !== []);
        $connection->stop();
        $this->received = [];

        $this->runFor(0.3);

        $this->assertCount(1, $this->statuses);
        $this->assertSame([], $this->received);
    }

    /**
     * @param  string  $answer  to the request for a WebSocket
     */
    #[TestWith(["SSH-2.0-x\r\n\r\n"])]
    #[TestWith(["HTTP/1.1 999 x\r\n\r\n"])]
    #[TestWith([null, '{"op":"error","status":500,"title":[]}'])]
    #[TestWith([null, '{"op":"data","topic":[],"data":{}}'])]
    #[TestWith([null, "\x88\x01x"])]
    #[TestWith([null, 'long'])]
    public function test_a_server_that_sends_nonsense_only_loses_its_own_connection(?string $answer, string $message = ''): void
    {
        $server = new SocketServer('127.0.0.1:0', [], $this->loop);
        $server->on('connection', fn (ConnectionInterface $connection) => $connection->once('data', function (string $request) use ($connection, $answer, $message): void {
            preg_match('/Sec-WebSocket-Key: (\S+)/i', $request, $key);
            $accept = base64_encode(sha1(($key[1] ?? '').'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            $frame = match (true) {
                $message === 'long' => (new Frame('"'.str_repeat('x', 3_000_000).'"', true, Frame::OP_TEXT))->getContents(),
                str_starts_with($message, '{') => (new Frame($message, true, Frame::OP_TEXT))->getContents(),
                default => $message,
            };
            $connection->write($answer ?? "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n{$frame}");
        }));

        $connection = $this->connect(['calls'], url: str_replace('tcp', 'http', (string) $server->getAddress()));
        $this->runUntil(fn (): bool => in_array(InstanceStatus::Offline, array_column($this->statuses, 0), true));
        $connection->stop();
        $server->close();
    }

    /**
     * @param  list<string>  $topics
     */
    private function connect(array $topics, string $token = Simulator::TOKEN, ?string $url = null): LiveConnection
    {
        $connection = new LiveConnection(
            $this->loop,
            new Connector($this->loop, new GuardedConnector(new SocketConnector([], $this->loop))),
            $url ?? $this->simulator->url(),
            $token,
            array_fill_keys($topics, []),
            function (InstanceStatus $status, ?string $detail): void {
                $this->statuses[] = [$status, $detail];
            },
            function (string $topic, array $data): void {
                $this->received[] = [$topic, $data];
            },
            function (string $frame): void {
                $this->frames[] = $frame;
            },
        );
        $connection->start();

        return $connection;
    }

    /**
     * @return list<string>
     */
    private function types(string $topic): array
    {
        return array_values(array_map(
            fn (array $message): string => $message[1]['type'],
            array_filter($this->received, fn (array $message): bool => $message[0] === $topic),
        ));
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
