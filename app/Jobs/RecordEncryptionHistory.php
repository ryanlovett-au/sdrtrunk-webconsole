<?php

namespace App\Jobs;

use App\Models\Talkgroup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Keeps what the relay learned about whether a talkgroup is normally encrypted, so that it is still known when the
 * relay restarts.
 */
class RecordEncryptionHistory implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  int  $observedAt  epoch milliseconds
     */
    public function __construct(
        public string $talkgroupId,
        public bool $normallyEncrypted,
        public int $encryptedStreak,
        public int $clearStreak,
        public int $observedAt,
    ) {}

    public function handle(): void
    {
        // Jobs can run out of order, so only a newer observation replaces the stored one
        Talkgroup::query()
            ->whereKey($this->talkgroupId)
            ->where('encryption_observed_at', '<=', $this->observedAt)
            ->update([
                'normally_encrypted' => $this->normallyEncrypted,
                'encrypted_streak' => $this->encryptedStreak,
                'clear_streak' => $this->clearStreak,
                'encryption_observed_at' => $this->observedAt,
            ]);
    }
}
