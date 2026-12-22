<?php

namespace App\Sdrtrunk;

/**
 * A playlist in a configuration export.
 */
readonly class ExportedPlaylist
{
    /**
     * @param  int  $scripts  aliases that run a program on the radio machine when they are heard
     * @param  int  $streams  streaming services that calls are sent to
     * @param  list<array{name: string, cards: list<array{list: string, name: string, protocol: string, number: int}>}>  $layout  the console's groups, empty when the playlist has none
     */
    public function __construct(
        public string $name,
        public string $xml,
        public int $channels,
        public int $aliases,
        public array $layout,
        public int $scripts = 0,
        public int $streams = 0,
    ) {}

    public function cards(): int
    {
        return array_sum(array_map(fn (array $group): int => count($group['cards']), $this->layout));
    }
}
