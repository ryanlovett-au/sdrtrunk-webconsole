<?php

namespace App\Sdrtrunk;

use XMLReader;
use ZipArchive;

/**
 * The zip file that the Radio Console build of sdrtrunk writes with File > Export Configuration.
 */
readonly class ConfigurationExport
{
    private const string FORMAT = 'sdrtrunk-configuration';

    private const int FORMAT_VERSION = 1;

    /** The type of an alias action that runs a program */
    private const string SCRIPT_ACTION = 'scriptAction';

    private const int MAX_PLAYLIST_BYTES = 16 * 1024 * 1024;

    /** Of all playlists together, which are in memory at once */
    private const int MAX_TOTAL_BYTES = 16 * 1024 * 1024;

    private const int MAX_JSON_BYTES = 8 * 1024 * 1024;

    private const int MAX_PLAYLISTS = 50;

    /**
     * @param  non-empty-array<string, ExportedPlaylist>  $playlists  by name
     * @param  string  $current  the name of the playlist that was in use
     * @param  list<array<string, mixed>>  $tuners  the settings of each tuner
     */
    private function __construct(
        public array $playlists,
        public string $current,
        public array $tuners,
    ) {}

    /**
     * @throws InvalidExportException
     */
    public static function fromFile(string $path): self
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidExportException(__('This is not a zip file.'));
        }

        try {
            return self::fromZip($zip);
        } finally {
            $zip->close();
        }
    }

    private static function fromZip(ZipArchive $zip): self
    {
        $manifest = self::json($zip, 'manifest.json');

        if (($manifest['format'] ?? null) !== self::FORMAT) {
            throw new InvalidExportException(__('This is not a configuration that sdrtrunk exported.'));
        }

        if (($manifest['formatVersion'] ?? null) !== self::FORMAT_VERSION) {
            throw new InvalidExportException(__('This file was made by a newer sdrtrunk than this app understands.'));
        }

        $playlists = [];
        $current = null;
        $bytes = 0;

        foreach (array_slice(self::objects($manifest['playlists'] ?? null), 0, self::MAX_PLAYLISTS) as $entry) {
            $file = (string) ($entry['name'] ?? '');
            $xml = self::read($zip, 'playlists/'.$file, self::MAX_PLAYLIST_BYTES)
                ?? throw new InvalidExportException(__('The file is damaged: the playlist :name is missing.', ['name' => $file]));

            $bytes += strlen($xml);

            if ($bytes > self::MAX_TOTAL_BYTES) {
                throw new InvalidExportException(__('The playlists in this file are too large together.'));
            }

            $name = (string) preg_replace('/\.xml$/i', '', $file);
            $counts = self::count($xml, $name);

            $playlists[$name] = new ExportedPlaylist($name, $xml, $counts['channel'], $counts['alias'], self::layout(
                ($entry['consoleLayout'] ?? false) ? self::json($zip, "playlists/{$name}.console.json") : [],
            ), $counts['script'], $counts['stream']);

            if ($file === ($manifest['currentPlaylist'] ?? null)) {
                $current = $name;
            }
        }

        if ($playlists === []) {
            throw new InvalidExportException(__('There are no playlists in this file.'));
        }

        $tuners = ($manifest['tuners'] ?? false) ? self::json($zip, 'tuners/tuner_configuration.json') : [];

        return new self($playlists, $current ?? (string) array_key_first($playlists), self::objects($tuners['tunerConfigurations'] ?? null));
    }

    /**
     * The number of channels, aliases, scripts and streams in a playlist file.
     *
     * @return array{channel: int, alias: int, script: int, stream: int}
     */
    private static function count(string $xml, string $name): array
    {
        $counts = ['channel' => 0, 'alias' => 0, 'script' => 0, 'stream' => 0];
        $isPlaylist = false;
        $errors = libxml_use_internal_errors(true);

        try {
            $reader = XMLReader::XML($xml, null, LIBXML_NONET);

            if ($reader instanceof XMLReader) {
                while ($reader->read()) {
                    if ($reader->nodeType !== XMLReader::ELEMENT) {
                        // sdrtrunk's XML library takes the type as an element too
                        $counts['script'] += (int) (trim($reader->value) === self::SCRIPT_ACTION);

                        continue;
                    }

                    while ($reader->moveToNextAttribute()) {
                        $counts['script'] += (int) (trim($reader->value) === self::SCRIPT_ACTION);
                    }

                    $reader->moveToElement();

                    if ($reader->depth === 0) {
                        $isPlaylist = $reader->localName === 'playlist';
                    } elseif ($reader->depth === 1 && in_array($reader->localName, ['channel', 'alias', 'stream'], true)) {
                        $counts[$reader->localName]++;
                    }
                }
            }

            if (! $isPlaylist || libxml_get_errors() !== []) {
                throw new InvalidExportException(__('The file is damaged: the playlist :name can’t be read.', ['name' => $name]));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }

        return $counts;
    }

    /**
     * The groups of a console layout in their order, with the talkgroup that each card is for.
     *
     * @param  array<string, mixed>  $layout
     * @return list<array{name: string, cards: list<array{list: string, name: string, protocol: string, number: int}>}>
     */
    private static function layout(array $layout): array
    {
        $groups = self::objects($layout['groups'] ?? null);
        usort($groups, fn (array $a, array $b): int => ($a['displayOrder'] ?? 0) <=> ($b['displayOrder'] ?? 0));

        return array_map(function (array $group): array {
            $cards = [];

            foreach (self::objects($group['cards'] ?? null) as $card) {
                $signature = $card['signature'] ?? null;

                if (is_array($signature) && is_int($signature['talkgroup'] ?? null)) {
                    $cards[] = [
                        'list' => (string) ($signature['aliasListName'] ?? ''),
                        'name' => (string) ($signature['aliasName'] ?? ''),
                        'protocol' => (string) ($signature['protocol'] ?? ''),
                        'number' => $signature['talkgroup'],
                    ];
                }
            }

            return ['name' => (string) ($group['name'] ?? ''), 'cards' => $cards];
        }, $groups);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function objects(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [], is_array(...)));
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(ZipArchive $zip, string $entry): array
    {
        $data = json_decode((string) self::read($zip, $entry, self::MAX_JSON_BYTES), true);

        return is_array($data) ? $data : throw new InvalidExportException($entry === 'manifest.json'
            ? __('This is not a configuration that sdrtrunk exported.')
            : __('The file is damaged: :name can’t be read.', ['name' => $entry]));
    }

    /**
     * Reads no more than the limit, whatever size the zip says the entry has.
     */
    private static function read(ZipArchive $zip, string $entry, int $limit): ?string
    {
        $stream = $zip->getStream($entry);

        if ($stream === false) {
            return null;
        }

        $content = (string) stream_get_contents($stream, $limit + 1);
        fclose($stream);

        return strlen($content) <= $limit ? $content : throw new InvalidExportException(__(':name in this file is too large.', ['name' => $entry]));
    }
}
