<?php

namespace App\Sdrtrunk;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * sdrtrunk's web API over HTTP. Live calls and audio come over its WebSocket, see {@see LiveConnection}.
 */
class ApiClient
{
    public const string BASE_PATH = '/api/v1';

    private const int PAGE_SIZE = 500;

    public function __construct(
        private readonly string $url,
        #[\SensitiveParameter] private readonly string $token,
    ) {}

    /**
     * sdrtrunk's version.
     *
     * @throws ApiException
     */
    public function version(): string
    {
        return (string) ($this->get('/system')['version'] ?? 'unknown');
    }

    /**
     * Checks that the token may read the aliases.
     *
     * @throws ApiException
     */
    public function checkAliases(): void
    {
        $this->get('/aliases', ['limit' => 1]);
    }

    /**
     * Every alias of the loaded playlist.
     *
     * @return list<Alias>
     *
     * @throws ApiException
     */
    public function aliases(): array
    {
        $aliases = [];
        $cursor = null;

        do {
            $page = $this->get('/aliases', array_filter(['limit' => self::PAGE_SIZE, 'cursor' => $cursor]));

            if (! is_array($page['items'] ?? null)) {
                throw new ApiException(__('sdrtrunk sent a list of aliases that this app does not understand.'));
            }

            foreach ($page['items'] as $item) {
                $aliases[] = Alias::fromArray($item);
            }

            $previous = $cursor;
            $cursor = $page['nextCursor'] ?? null;
        } while ($cursor !== null && $cursor !== $previous);

        return $aliases;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    private function get(string $path, array $query = []): array
    {
        try {
            // Redirects are not followed, so the token only goes to the address the admin entered
            $response = Http::withToken($this->token)
                ->acceptJson()
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(15)
                ->get(rtrim($this->url, '/').self::BASE_PATH.$path, $query);
        } catch (ConnectionException) {
            throw new ApiException(__('No answer from :url. Check the address, that sdrtrunk’s web server is on, and the private link to the radio machine.', ['url' => $this->url]));
        }

        if (! $response->ok()) {
            throw ApiException::fromStatus($response->status(), $response->json('title'));
        }

        $data = $response->json();

        // Another web server can answer any path with a page of its own
        return is_array($data) ? $data : throw ApiException::fromStatus(404);
    }
}
