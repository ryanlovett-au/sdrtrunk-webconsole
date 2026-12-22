<?php

namespace Tests\Feature\Relay;

use App\Relay\ConsoleAccess;
use App\Relay\ConsoleServer;
use App\Relay\Switchboard;
use App\Relay\TicketRedeemer;
use Closure;
use DomainException;
use Ratchet\Client\Connector;
use Ratchet\Client\WebSocket;
use Ratchet\RFC6455\Messaging\Frame;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\Connector as SocketConnector;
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

    /** @var array<string, int> who may use the console, by grant */
    private array $users = ['7:old' => 7, '8:old' => 8];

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
            /** @var array<string, string> */
            private array $tickets = ['good' => '7:old', 'revoked' => '9:old'];

            public function redeem(string $ticket): PromiseInterface
            {
                // For as many consoles as needed
                if (str_starts_with($ticket, 'many')) {
                    return resolve('8:old');
                }

                $grant = $this->tickets[$ticket] ?? null;
                unset($this->tickets[$ticket]);

                return resolve($grant);
            }
        };

        $access = new class($this->users) extends ConsoleAccess
        {
            /**
             * @param  array<string, int>  $users
             */
            public function __construct(private array &$users) {}

            public function check(array $grants): array
            {
                return array_intersect_key($this->users, array_flip($grants));
            }
        };

        $this->server = new ConsoleServer($this->loop, '127.0.0.1:0', $this->switchboard, $tickets, $access, self::ORIGIN, fn (string $line) => null);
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

    public function test_a_ticket_of_a_user_who_was_disabled_since_is_refused(): void
    {
        $this->connect(['type' => 'auth', 'ticket' => 'revoked']);
        $this->runUntil(fn (): bool => $this->closeCode !== null);

        $this->assertSame(ConsoleServer::CLOSE_UNAUTHORIZED, $this->closeCode);
        $this->assertSame([], $this->switchboard->clients());
    }

    public function test_users_who_lost_access_are_disconnected_when_it_is_checked(): void
    {
        $this->connect(['type' => 'auth', 'ticket' => 'good']);
        $this->runUntil(fn (): bool => $this->messages !== []);

        $this->server->checkAccess();
        $this->assertNull($this->closeCode);

        // The user has a new password
        $this->users = ['7:new' => 7];
        $this->server->checkAccess();
        $this->runUntil(fn (): bool => $this->closeCode !== null);
        $this->assertSame(ConsoleServer::CLOSE_DISABLED, $this->closeCode);
    }

    public function test_one_user_can_only_have_so_many_consoles(): void
    {
        $auth = $this->frame('{"type":"auth","ticket":"many"}', Frame::OP_TEXT);
        array_map(fn (int $i): object => $this->rawConnect($auth, "192.0.2.{$i}"), range(1, 20));
        $this->runUntil(fn (): bool => count($this->switchboard->clients()) === 20);

        $this->connect(['type' => 'auth', 'ticket' => 'many']);
        $this->runUntil(fn (): bool => $this->closeCode !== null);
        $this->assertSame(ConsoleServer::CLOSE_TOO_MANY, $this->closeCode);

        $this->connect(['type' => 'auth', 'ticket' => 'good']);
        $this->runUntil(fn (): bool => $this->messages !== []);
        $this->assertCount(21, $this->switchboard->clients());
    }

    public function test_a_connection_that_sends_too_much_before_it_signs_in_is_dropped(): void
    {
        $this->assertDropped($this->frame(str_repeat('x', 9000), Frame::OP_TEXT));
    }

    public function test_a_message_in_very_many_pieces_is_dropped(): void
    {
        $this->assertDropped($this->frame('', Frame::OP_TEXT, false).str_repeat($this->frame('', Frame::OP_CONTINUE, false), 150));
    }

    public function test_an_operator_who_sends_very_many_frames_is_dropped(): void
    {
        $ticket = $this->frame('{"type":"auth","ticket":"good"}', Frame::OP_TEXT);

        $this->assertDropped($ticket.str_repeat($this->frame('{"type":"ping"}', Frame::OP_TEXT), 310));
        $this->assertSame([], $this->switchboard->clients());
    }

    public function test_a_message_in_a_few_pieces_is_fine(): void
    {
        $this->rawConnect($this->frame('{"type":"auth",', Frame::OP_TEXT, false).$this->frame('"ticket":"good"}', Frame::OP_CONTINUE));
        $this->runUntil(fn (): bool => $this->switchboard->clients() !== []);

        $this->assertSame(7, $this->switchboard->clients()[0]->userId);
    }

    public function test_attempts_from_another_site_do_not_use_up_those_of_the_operator(): void
    {
        $answers = array_map(fn (): object => $this->rawConnect(origin: 'https://evil.test'), range(1, 61));
        $this->runUntil(fn (): bool => ! in_array(false, array_column($answers, 'closed'), true));
        $this->assertStringContainsString('403 Forbidden', $answers[60]->received);

        $own = $this->rawConnect();
        $this->runUntil(fn (): bool => $own->received !== '');
        $this->assertStringContainsString('101 Switching Protocols', $own->received);
    }

    public function test_only_so_many_connections_of_one_address_can_wait_to_sign_in(): void
    {
        $answers = array_map(fn (): object => $this->rawConnect(address: '2001:db8:1:2::'.dechex(random_int(1, 65535))), range(1, 21));
        $other = $this->rawConnect(address: '2001:db8:1:3::1');
        $this->runUntil(fn (): bool => ! in_array('', array_column([...$answers, $other], 'received'), true));

        $refused = array_filter($answers, fn (object $answer): bool => str_contains($answer->received, '429 Too Many Requests'));
        $this->assertCount(1, $refused);
        $this->assertStringContainsString('101 Switching Protocols', $other->received);
    }

    private function assertDropped(string $data): void
    {
        $connection = $this->rawConnect($data);
        $this->runUntil(fn (): bool => $connection->closed);

        $this->assertStringContainsString('101 Switching Protocols', $connection->received);
    }

    /**
     * Connects without a WebSocket client, to send what no browser would.
     *
     * @return object{received: string, closed: bool}
     */
    private function rawConnect(string $data = '', string $address = '192.0.2.1', string $origin = self::ORIGIN): object
    {
        $state = new class
        {
            public string $received = '';

            public bool $closed = false;
        };

        (new SocketConnector([], $this->loop))->connect((string) preg_replace('#^ws://|/console$#', '', $this->server->url()))->then(
            function (ConnectionInterface $connection) use ($state, $data, $address, $origin): void {
                $connection->on('data', function (string $received) use ($state, $connection, &$data): void {
                    $state->received .= $received;
                    $connection->write($data);
                    $data = '';
                });
                $connection->on('close', function () use ($state): void {
                    $state->closed = true;
                });
                $connection->write(implode("\r\n", [
                    'GET /console HTTP/1.1', 'Host: console.test', 'Upgrade: websocket', 'Connection: Upgrade', 'Sec-WebSocket-Version: 13',
                    'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==', 'Origin: '.$origin, 'X-Real-IP: '.$address, '', '',
                ]));
            },
        );

        return $state;
    }

    private function frame(string $payload, int $opcode, bool $final = true): string
    {
        return (new Frame($payload, $final, $opcode))->maskPayload()->getContents();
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
