<?php

namespace App\Sdrtrunk;

/**
 * A call as sdrtrunk describes it.
 */
readonly class Call
{
    /**
     * @param  int  $key  unique only while that sdrtrunk keeps running
     * @param  bool  $toTalkgroup  false for a call to a radio
     * @param  list<array{value: int, fullyQualified: string|null}>  $patched  the talkgroups of a patch
     */
    public function __construct(
        public int $key,
        public bool $active,
        public string $type,
        public int $startedAt,
        public int $duration,
        public ?string $protocol,
        public ?string $system,
        public ?string $site,
        public ?string $channel,
        public ?int $frequency,
        public int $timeslot,
        public ?string $aliasList,
        public bool $toTalkgroup,
        public ?int $toValue,
        public ?string $toLabel,
        public ?string $toAlias,
        public ?string $toFullyQualified,
        public ?int $fromValue,
        public ?string $fromLabel,
        public ?string $fromAlias,
        public ?string $talkerAlias,
        public array $patched,
        public bool $encrypted,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $to = is_array($data['to'] ?? null) ? $data['to'] : [];
        $from = is_array($data['from'] ?? null) ? $data['from'] : [];
        $patched = is_array($data['patchedTalkgroups'] ?? null) ? $data['patchedTalkgroups'] : [];

        return new self(
            key: (int) $data['callKey'],
            active: ($data['state'] ?? null) === 'ACTIVE',
            type: (string) ($data['type'] ?? 'UNKNOWN'),
            startedAt: (int) ($data['startMs'] ?? 0),
            duration: (int) ($data['durationMs'] ?? 0),
            protocol: $data['protocol'] ?? null,
            system: $data['system'] ?? null,
            site: $data['site'] ?? null,
            channel: $data['channel'] ?? null,
            frequency: $data['frequency'] ?? null,
            timeslot: (int) ($data['timeslot'] ?? 0),
            aliasList: $data['aliasList'] ?? null,
            toTalkgroup: in_array($to['form'] ?? null, ['TALKGROUP', 'PATCH_GROUP'], true),
            toValue: $to['value'] ?? null,
            toLabel: $to['formatted'] ?? null,
            toAlias: $to['alias'] ?? null,
            toFullyQualified: $to['fullyQualified'] ?? null,
            fromValue: $from['value'] ?? null,
            fromLabel: $from['formatted'] ?? null,
            fromAlias: $from['alias'] ?? null,
            talkerAlias: $data['talkerAlias'] ?? null,
            patched: array_values(array_map(
                fn (array $talkgroup): array => ['value' => (int) $talkgroup['value'], 'fullyQualified' => $talkgroup['fullyQualified'] ?? null],
                $patched,
            )),
            encrypted: (bool) ($data['encrypted'] ?? false),
        );
    }
}
