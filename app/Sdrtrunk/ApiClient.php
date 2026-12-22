<?php

namespace App\Sdrtrunk;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * sdrtrunk's web API over HTTP. Live calls and audio come over its WebSocket, see {@see LiveConnection}.
 */
class ApiClient
{
    public const string BASE_PATH = '/api/v1';

    /** Far more than any playlist has. Something that isn't sdrtrunk could go on forever. */
    private const int MAX_ALIASES = 100_000;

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
        return array_map(Alias::fromArray(...), $this->aliasRecords());
    }

    /**
     * Every alias of the loaded playlist, as sdrtrunk sends it.
     *
     * @return list<array<string, mixed>>
     *
     * @throws ApiException
     */
    public function aliasRecords(): array
    {
        $aliases = [];
        $cursor = null;

        do {
            $page = $this->get('/aliases', array_filter(['limit' => self::PAGE_SIZE, 'cursor' => $cursor]));

            if (! is_array($page['items'] ?? null)) {
                throw new ApiException(__('sdrtrunk sent a list of aliases that this app does not understand.'));
            }

            foreach ($page['items'] as $item) {
                $aliases[] = (array) $item;
            }

            $previous = $cursor;
            $cursor = $page['nextCursor'] ?? null;
        } while ($cursor !== null && $cursor !== $previous && count($aliases) < self::MAX_ALIASES);

        return $aliases;
    }

    /**
     * An alias, with the version that a change to it has to name.
     *
     * @return array{alias: array<string, mixed>, version: string}
     *
     * @throws ApiException
     */
    public function alias(int $id): array
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request->get('/aliases/'.$id), missing: true);

        if ($response->notFound()) {
            throw new ApiException(__('sdrtrunk no longer has this alias. Reload to see what it has now.'));
        }

        return ['alias' => (array) $response->json(), 'version' => (string) $response->header('ETag')];
    }

    /**
     * @param  array<string, mixed>  $alias
     * @return array<string, mixed> the alias as sdrtrunk made it, with its id
     *
     * @throws ApiException
     */
    public function createAlias(array $alias): array
    {
        return (array) $this->send(fn (PendingRequest $request): Response => $request->post('/aliases', $alias))->json();
    }

    /**
     * Changes the fields that are given, and clears those that are null.
     *
     * @param  array<string, mixed>  $changes
     * @param  string  $version  of the alias that the changes were made to
     * @return array<string, mixed> the alias as it is now
     *
     * @throws ApiException
     */
    public function patchAlias(int $id, array $changes, string $version): array
    {
        return (array) $this->send(fn (PendingRequest $request): Response => $request
            ->withHeader('If-Match', $version)
            ->patch('/aliases/'.$id, $changes))->json();
    }

    /**
     * @throws ApiException
     */
    public function deleteAlias(int $id, string $version): void
    {
        $this->send(fn (PendingRequest $request): Response => $request->withHeader('If-Match', $version)->delete('/aliases/'.$id));
    }

    /**
     * What the token may do.
     *
     * @return list<string>
     *
     * @throws ApiException
     */
    public function permissions(): array
    {
        return array_values(array_filter((array) ($this->get('/auth/me')['permissions'] ?? []), is_string(...)));
    }

    /**
     * @return list<string>
     *
     * @throws ApiException
     */
    public function playlistNames(): array
    {
        return array_map(strval(...), array_column((array) ($this->get('/playlists')['items'] ?? []), 'name'));
    }

    /**
     * Add a playlist file as a new playlist, next to the ones sdrtrunk already has.
     *
     * @throws ApiException
     */
    public function importPlaylist(string $name, string $xml): void
    {
        $this->send(fn (PendingRequest $request): Response => $request
            ->withBody($xml, 'application/xml')
            ->withQueryParameters(['name' => $name])
            ->post('/playlists/import'));
    }

    /**
     * Stop the channels of the active playlist and load another one.
     *
     * @return array{started: list<string>, failed: list<string>} the channels that start automatically
     *
     * @throws ApiException
     */
    public function activatePlaylist(string $name, bool $startChannels = true): array
    {
        $result = $this->send(fn (PendingRequest $request): Response => $request
            ->timeout(30)
            ->post('/playlists/'.rawurlencode($name).'/activate', ['startAutoStart' => $startChannels]))->json();

        return [
            'started' => array_values(array_map(strval(...), (array) ($result['started'] ?? []))),
            'failed' => array_values(array_map(
                fn (array $failure): string => ($failure['name'] ?? '?').': '.($failure['error'] ?? '?'),
                (array) ($result['failed'] ?? []),
            )),
        ];
    }

    /**
     * The settings of every tuner that has any, by the tuner's key.
     *
     * @return array<string, array{name: string, configuration: array<string, mixed>, version: string}>
     *
     * @throws ApiException
     */
    public function tuners(): array
    {
        $tuners = [];

        foreach ((array) ($this->get('/tuners')['items'] ?? []) as $tuner) {
            $path = '/tuners/'.rawurlencode((string) $tuner['key']).'/configuration';
            $response = $this->send(fn (PendingRequest $request): Response => $request->get($path), missing: true);

            if ($response->ok() && is_array($response->json())) {
                $tuners[(string) $tuner['key']] = [
                    'name' => (string) ($tuner['name'] ?? $tuner['key']),
                    'configuration' => $response->json(),
                    'version' => $response->header('ETag'),
                ];
            }
        }

        return $tuners;
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @param  string  $version  of the configuration that this one was made from
     *
     * @throws ApiException
     */
    public function configureTuner(string $key, array $configuration, string $version): void
    {
        $this->send(fn (PendingRequest $request): Response => $request
            ->withHeader('If-Match', $version)
            ->withBody(json_encode($configuration, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'application/json')
            ->put('/tuners/'.rawurlencode($key).'/configuration'));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    private function get(string $path, array $query = []): array
    {
        $data = $this->send(fn (PendingRequest $request): Response => $request->get($path, $query))->json();

        // Another web server can answer any path with a page of its own
        return is_array($data) ? $data : throw ApiException::fromStatus(404);
    }

    /**
     * @param  callable(PendingRequest): Response  $send
     * @param  bool  $missing  whether a 404 is an answer rather than an error
     *
     * @throws ApiException
     */
    private function send(callable $send, bool $missing = false): Response
    {
        try {
            // Redirects are not followed, so the token only goes to the address the admin entered
            $response = $send(Http::baseUrl(rtrim($this->url, '/').self::BASE_PATH)
                ->withToken($this->token)
                ->acceptJson()
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(15));
        } catch (ConnectionException) {
            throw new ApiException(__('No answer from :url. Check the address, that sdrtrunk’s web server is on, and the private link to the radio machine.', ['url' => $this->url]));
        }

        if (! $response->successful() && ! ($missing && $response->notFound())) {
            throw ApiException::fromStatus($response->status(), $response->json('title'), $response->json('detail'));
        }

        return $response;
    }
}
