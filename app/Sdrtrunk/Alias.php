<?php

namespace App\Sdrtrunk;

/**
 * An alias from sdrtrunk's playlist.
 */
readonly class Alias
{
    /**
     * Alias identifier types that name a talkgroup, as sdrtrunk spells them.
     */
    private const array TALKGROUP_TYPES = [
        'talkgroup', 'talkgroupRange', 'dmrTimeslotTalkgroup', 'nxdnTypeDTalkgroup', 'nxdnTypeDTalkgroupRange',
        'p25FullyQualifiedTalkgroup', 'tetraTalkgroup',
    ];

    /**
     * @param  list<array<string, mixed>>  $talkgroups  the identifiers that are talkgroups or talkgroup ranges
     */
    public function __construct(
        public int $id,
        public string $list,
        public string $name,
        public ?string $group,
        public ?string $color,
        public ?string $icon,
        public array $talkgroups,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $identifiers = is_array($data['ids'] ?? null) ? $data['ids'] : [];

        return new self(
            id: (int) $data['id'],
            list: (string) ($data['list'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            group: $data['group'] ?? null,
            color: $data['color'] ?? null,
            icon: $data['iconName'] ?? null,
            talkgroups: array_values(array_filter(
                $identifiers,
                fn (mixed $identifier): bool => is_array($identifier) && in_array($identifier['type'] ?? null, self::TALKGROUP_TYPES, true),
            )),
        );
    }

    /**
     * The talkgroup numbers as text, for example "1201, 200–299".
     */
    public function numbers(): string
    {
        return collect($this->talkgroups)
            ->map(fn (array $talkgroup): string => isset($talkgroup['min'], $talkgroup['max'])
                ? $talkgroup['min'].'–'.$talkgroup['max']
                : (string) ($talkgroup['value'] ?? '?'))
            ->implode(', ');
    }
}
