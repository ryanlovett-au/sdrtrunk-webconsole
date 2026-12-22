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

    /** Longer texts are cut off. They are kept for the activity log, and go to every browser. */
    private const int MAX_TEXT = 200;

    private const int MAX_PATCHED = 100;

    /** The end of the year 9999 and a day, in milliseconds. A radio machine can send anything. */
    private const int MAX_TIME = 253_402_300_799_999;

    private const int MAX_DURATION = 86_400_000;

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
            startedAt: max(0, min((int) ($data['startMs'] ?? 0), self::MAX_TIME)),
            duration: max(0, min((int) ($data['durationMs'] ?? 0), self::MAX_DURATION)),
            protocol: self::text($data['protocol'] ?? null),
            system: self::text($data['system'] ?? null),
            site: self::text($data['site'] ?? null),
            channel: self::text($data['channel'] ?? null),
            frequency: $data['frequency'] ?? null,
            timeslot: (int) ($data['timeslot'] ?? 0),
            aliasList: self::text($data['aliasList'] ?? null),
            toTalkgroup: in_array($to['form'] ?? null, ['TALKGROUP', 'PATCH_GROUP'], true),
            toValue: $to['value'] ?? null,
            toLabel: self::text($to['formatted'] ?? null),
            toAlias: self::text($to['alias'] ?? null),
            toFullyQualified: self::text($to['fullyQualified'] ?? null),
            fromValue: $from['value'] ?? null,
            fromLabel: self::text($from['formatted'] ?? null),
            fromAlias: self::text($from['alias'] ?? null),
            talkerAlias: self::text($data['talkerAlias'] ?? null),
            patched: array_values(array_map(
                fn (array $talkgroup): array => ['value' => (int) $talkgroup['value'], 'fullyQualified' => self::text($talkgroup['fullyQualified'] ?? null)],
                array_slice($patched, 0, self::MAX_PATCHED),
            )),
            encrypted: (bool) ($data['encrypted'] ?? false),
        );
    }

    /**
     * A text of sdrtrunk to show. Anything that isn't one is left out.
     */
    public static function text(mixed $value): ?string
    {
        return is_scalar($value) ? mb_substr((string) $value, 0, self::MAX_TEXT) : null;
    }
}
