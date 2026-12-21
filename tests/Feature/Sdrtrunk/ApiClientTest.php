<?php

namespace Tests\Feature\Sdrtrunk;

use App\Sdrtrunk\ApiClient;
use App\Sdrtrunk\ApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApiClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_version_is_read_with_the_token(): void
    {
        Http::fake(['sdrtrunk.test:8080/api/v1/system' => Http::response(['version' => 'nightly'])]);

        $this->assertSame('nightly', $this->client()->version());

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer secret'));
    }

    public function test_every_page_of_aliases_is_read(): void
    {
        $recorded = json_decode((string) file_get_contents(resource_path('simulator/recording.json')), true)['aliases'];

        Http::fakeSequence()
            ->push(['items' => array_slice($recorded, 0, 3), 'nextCursor' => '3'])
            ->push(['items' => array_slice($recorded, 3), 'nextCursor' => null]);

        $aliases = $this->client()->aliases();

        $this->assertSame(['Fire Dispatch', 'Works Channels', 'EMS Dispatch', 'Engine 1'], array_column($aliases, 'name'));
        $this->assertSame([['type' => 'talkgroup', 'value' => 1201, 'protocol' => 'APCO25']], $aliases[2]->talkgroups);
        $this->assertSame([], $aliases[3]->talkgroups, 'A radio is not a talkgroup');

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => ($request->data()['cursor'] ?? null) === '3');
    }

    #[DataProvider('refusals')]
    public function test_refusals_are_explained(int $status, string $title, string $expected, bool $tokenRefused): void
    {
        Http::fake(['*' => Http::response(['title' => $title, 'status' => $status], $status)]);

        try {
            $this->client()->version();
            $this->fail('Expected an exception');
        } catch (ApiException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
            $this->assertSame($tokenRefused, $e->tokenRefused);
        }
    }

    /**
     * @return array<string, array{int, string, string, bool}>
     */
    public static function refusals(): array
    {
        return [
            'unknown token' => [401, 'Unauthorized', 'refused the API token', true],
            'temporary password' => [403, 'Password change required', 'temporary password', true],
            'missing permission' => [403, 'Forbidden', 'missing a permission', true],
            'older sdrtrunk' => [404, 'Not Found', 'not with sdrtrunk', false],
            'server error' => [500, 'Server error', 'HTTP 500', false],
        ];
    }

    public function test_another_web_server_is_recognised(): void
    {
        Http::fake(['*' => Http::response('<html>Welcome to nginx</html>')]);

        $this->expectExceptionMessage('not with sdrtrunk');

        $this->client()->version();
    }

    public function test_no_answer_is_explained(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 7'));

        $this->expectExceptionMessage('No answer from http://sdrtrunk.test:8080');

        $this->client()->version();
    }

    private function client(): ApiClient
    {
        return new ApiClient('http://sdrtrunk.test:8080', 'secret');
    }
}
