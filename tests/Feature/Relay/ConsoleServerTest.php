<?php

namespace Tests\Feature\Relay;

use App\Relay\ConsoleServer;
use App\Relay\Switchboard;
use App\Relay\TicketRedeemer;
use Closure;
use DomainException;
use Ratchet\Client\Connector;
use Ratchet\Client\WebSocket;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Promise\PromiseInterface;
use Tests\TestCase;
use Throwable;

use function React\Promise\resolve;

/**
 * Connects real WebSocket clients to the server, on one event loop.
 */
class ConsoleServerTest extends TestCase
{
    private const string ORIGIN = 'https://console.test';

    private LoopInterface $loop;

    private Switchboard $switchboard;

    private ConsoleServer $server;

    /** @var list<array<string, mixed>> */
    private array $messages = [];

    private ?int $closeCode = null;

    private ?Throwable $refusal = null;

    private ?WebSocket $socket = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loop = new StreamSelectLoop;
        Loop::set($this->loop);
        $this->switchboard = new Switchboard;
        $this->switchboard->setInstance('home', 'Home');

        $tickets = new class implements TicketRedeemer
        {
            /** @var array<string, int> */
            private array $tickets = ['good' => 7];

            public function redeem(string $ticket): PromiseInterface
            {
                $userId = $this->tickets[$ticket] ?? null;
                unset($this->tickets[$ticket]);

                return resolve($userId);
            }
        };

        $this->server = new ConsoleServer($this->loop, '127.0.0.1:0', $this->switchboard, $tickets, self::ORIGIN, fn (string $line) => null);
    }

    protected function tearDown(): void
    {
        $this->socket?->close();
        $this->server->close();

        parent::tearDown();
    }

    public function test_a_ticket_opens_the_console_once(): void
    {
        $this->connect(['type' => 'auth', 'ticket' => 'good']);
        $this->runUntil(fn (): bool => $this->messages !== []);

        $this->assertSame('ready', $this->messages[0]['type']);
        $this->assertSame('Home', $this->messages[0]['instances'][0]['name']);
        $this->assertSame(7, $this->switchboard->clients()[0]->userId);

        $this->socket?->close();
        $this->runUntil(fn (): bool => $this->switchboard->clients() === []);

        $this->connect(['type' => 'auth', 'ticket' => 'good']);
        $this->runUntil(fn (): bool => $this->closeCode !== null);
        $this->assertSame(ConsoleServer::CLOSE_UNAUTHORIZED, $this->closeCode);
    }

    public function test_other_first_messages_are_refused(): void
    {
        $this->connect(['type' => 'subscribe', 'talkgroups' => []]);
        $this->runUntil(fn (): bool => $this->closeCode !== null);

        $this->assertSame(ConsoleServer::CLOSE_UNAUTHORIZED, $this->closeCode);
        $this->assertSame([], $this->messages);
    }

    public function test_pages_of_other_sites_are_refused(): void
    {
        $this->connect(['type' => 'auth', 'ticket' => 'good'], origin: 'https://evil.test');
        $this->runUntil(fn (): bool => $this->refusal !== null);

        $this->assertInstanceOf(DomainException::class, $this->refusal);
        $this->assertStringContainsString('403 Forbidden', $this->refusal->getMessage());
    }

    public function test_other_paths_are_refused(): void
    {
        $this->connect(['type' => 'auth', 'ticket' => 'good'], url: str_replace('/console', '/other', $this->server->url()));
        $this->runUntil(fn (): bool => $this->refusal !== null);

        $this->assertStringContainsString('404 Not Found', (string) $this->refusal?->getMessage());
    }

    public function test_a_subscription_is_passed_on(): void
    {
        $this->connect(['type' => 'auth', 'ticket' => 'good']);
        $this->runUntil(fn (): bool => $this->messages !== []);

        $this->socket?->send((string) json_encode(['type' => 'subscribe', 'calls' => 'all', 'talkgroups' => [['id' => 'fire', 'audio' => true], ['id' => 'ems'], 'nonsense']]));
        $this->runUntil(fn (): bool => count($this->messages) === 2);

        $client = $this->switchboard->clients()[0];
        $this->assertSame('calls', $this->messages[1]['type']);
        $this->assertSame(['fire' => true, 'ems' => false], $client->talkgroups);
        $this->assertTrue($client->allCalls);
    }

    public function test_pings_of_the_page_are_answered(): void
    {
        $this->connect(['type' => 'auth', 'ticket' => 'good']);
        $this->runUntil(fn (): bool => $this->messages !== []);

        $this->socket?->send('{"type":"ping"}');
        $this->runUntil(fn (): bool => count($this->messages) === 2);

        $this->assertSame(['type' => 'pong'], $this->messages[1]);
    }

    public function test_a_disabled_user_is_disconnected(): void
    {
        $this->connect(['type' => 'auth', 'ticket' => 'good']);
        $this->runUntil(fn (): bool => $this->messages !== []);

        $this->server->disconnectUser(8);
        $this->assertNull($this->closeCode);

        $this->server->disconnectUser(7);
        $this->runUntil(fn (): bool => $this->closeCode !== null);
        $this->assertSame(ConsoleServer::CLOSE_DISABLED, $this->closeCode);
        $this->assertSame([], $this->switchboard->clients());
    }

    /**
     * @param  array<string, mixed>  $first
     */
    private function connect(array $first, string $origin = self::ORIGIN, ?string $url = null): void
    {
        $this->messages = [];
        $this->closeCode = $this->refusal = $this->socket = null;

        (new Connector($this->loop))($url ?? $this->server->url(), [], ['Origin' => $origin])->then(
            function (WebSocket $socket) use ($first): void {
                $this->socket = $socket;
                $socket->on('message', function (mixed $message): void {
                    $this->messages[] = json_decode((string) $message, true);
                });
                $socket->on('close', function (?int $code): void {
                    $this->closeCode = $code;
                });
                $socket->send((string) json_encode($first));
            },
            function (Throwable $e): void {
                $this->refusal = $e;
            },
        );
    }

    private function runUntil(Closure $condition): void
    {
        $timeout = $this->loop->addTimer(5, fn () => $this->loop->stop());
        $check = $this->loop->addPeriodicTimer(0.01, fn () => $condition() && $this->loop->stop() === null);
        $this->loop->run();
        $this->loop->cancelTimer($timeout);
        $this->loop->cancelTimer($check);

        $this->assertTrue($condition(), 'Timed out');
    }
}
