<?php

namespace App\Sdrtrunk;

/**
 * A call as sdrtrunk describes it.
 */
readonly class Call
{
    private const array ENCRYPTED_EVENTS = [
        'CALL_ENCRYPTED', 'CALL_GROUP_ENCRYPTED', 'CALL_PATCH_GROUP_ENCRYPTED', 'CALL_INTERCONNECT_ENCRYPTED', 'CALL_UNIT_TO_UNIT_ENCRYPTED',
    ];

    private const array VOICE_EVENTS = ['CALL', 'CALL_GROUP', 'CALL_PATCH_GROUP', 'CALL_INTERCONNECT', 'CALL_UNIT_TO_UNIT'];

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
     * An encrypted call, from a decode event. sdrtrunk only reports what it can turn into audio as a call, which on
     * most systems leaves out the encrypted ones.
     *
     * An event doesn't say when a call ends: it is just no longer updated.
     *
     * @param  array<string, mixed>  $event
     * @return self|null null for every other event
     */
    public static function fromEncryptedEvent(array $event): ?self
    {
        $type = (string) ($event['type'] ?? '');

        if (! in_array($type, self::ENCRYPTED_EVENTS, true)) {
            // Encryption that is only noticed during the call is added to the details, for example "ENCRYPTION:AES-256 KEY:1"
            $noticed = in_array($type, self::VOICE_EVENTS, true)
                && preg_match('/\b(ENCRYPTED\b|ENCRYPTION:|ALGORITHM( ID)?:)/', (string) ($event['details'] ?? '')) === 1;

            if (! $noticed) {
                return null;
            }
        }

        // Calls are numbered separately, and this keeps the two apart
        return self::fromArray(['callKey' => -(int) $event['eventKey'], 'state' => 'ACTIVE', 'encrypted' => true] + $event);
    }

    public function ended(): self
    {
        return new self(...['active' => false] + get_object_vars($this));
    }

    public function isFromEvent(): bool
    {
        return $this->key < 0;
    }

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
