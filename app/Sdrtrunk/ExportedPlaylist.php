<?php

namespace App\Sdrtrunk;

/**
 * A playlist in a configuration export.
 */
readonly class ExportedPlaylist
{
    /**
     * @param  list<array{name: string, cards: list<array{list: string, name: string, protocol: string, number: int}>}>  $layout  the console's groups, empty when the playlist has none
     */
    public function __construct(
        public string $name,
        public string $xml,
        public int $channels,
        public int $aliases,
        public array $layout,
    ) {}

    public function cards(): int
    {
        return array_sum(array_map(fn (array $group): int => count($group['cards']), $this->layout));
    }
}
