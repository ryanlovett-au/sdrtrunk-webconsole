<?php

namespace App\Relay;

use Closure;

/**
 * Learns which talkgroups are normally encrypted, as sdrtrunk's desktop console does, so that a call in the clear on
 * one of them can raise an alert: an encryption slip. A talkgroup is learned to be normally encrypted after three
 * encrypted calls in a row, and only forgotten after five calls in a row in the clear, so that one slip doesn't stop
 * the next from raising the alert too.
 *
 * Everything is in memory. Whoever is told of changes keeps them.
 *
 * @phpstan-type History array{normally_encrypted: bool, encrypted_streak: int, clear_streak: int}
 */
class EncryptionHistory
{
    public const int ENCRYPTED_CALLS_TO_LEARN = 3;

    public const int CLEAR_CALLS_TO_UNLEARN = 5;

    /** @var array<string, History> by talkgroup id */
    private array $talkgroups = [];

    /**
     * @param  Closure(string, History): void|null  $onChange  told the new history of a talkgroup, by its id
     */
    public function __construct(private readonly ?Closure $onChange = null) {}

    /**
     * What was kept of a talkgroup. What was learned since takes precedence, because it may not have been kept yet.
     *
     * @param  History  $history
     */
    public function remember(string $talkgroupId, array $history): void
    {
        $this->talkgroups[$talkgroupId] ??= [
            'normally_encrypted' => $history['normally_encrypted'],
            'encrypted_streak' => min(max(0, $history['encrypted_streak']), self::ENCRYPTED_CALLS_TO_LEARN),
            'clear_streak' => min(max(0, $history['clear_streak']), self::CLEAR_CALLS_TO_UNLEARN),
        ];
    }

    public function isNormallyEncrypted(string $talkgroupId): bool
    {
        return $this->talkgroups[$talkgroupId]['normally_encrypted'] ?? false;
    }

    /**
     * Records a call that ended.
     */
    public function record(string $talkgroupId, bool $encrypted): void
    {
        $before = $this->talkgroups[$talkgroupId] ?? ['normally_encrypted' => false, 'encrypted_streak' => 0, 'clear_streak' => 0];

        if ($encrypted) {
            $streak = min($before['encrypted_streak'] + 1, self::ENCRYPTED_CALLS_TO_LEARN);
            $after = ['normally_encrypted' => $before['normally_encrypted'] || $streak >= self::ENCRYPTED_CALLS_TO_LEARN, 'encrypted_streak' => $streak, 'clear_streak' => 0];
        } else {
            $streak = min($before['clear_streak'] + 1, self::CLEAR_CALLS_TO_UNLEARN);
            $after = ['normally_encrypted' => $before['normally_encrypted'] && $streak < self::CLEAR_CALLS_TO_UNLEARN, 'encrypted_streak' => 0, 'clear_streak' => $streak];
        }

        $this->talkgroups[$talkgroupId] = $after;

        if ($after !== $before && $this->onChange !== null) {
            ($this->onChange)($talkgroupId, $after);
        }
    }
}
