<?php

namespace App\Jobs;

use App\Enums\InstanceStatus;
use App\Models\Instance;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Stores a connection status that the relay observed.
 */
class RecordInstanceStatus implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  int  $observedAt  epoch milliseconds
     */
    public function __construct(
        public string $instanceId,
        public InstanceStatus $status,
        public ?string $detail,
        public int $observedAt,
    ) {}

    public function handle(): void
    {
        // Jobs can run out of order, so only a newer observation replaces the stored one
        Instance::query()
            ->whereKey($this->instanceId)
            ->where('status_observed_at', '<=', $this->observedAt)
            ->update([
                'status' => $this->status,
                'status_detail' => $this->detail,
                'status_observed_at' => $this->observedAt,
                ...($this->status === InstanceStatus::Online ? ['last_seen_at' => now()] : []),
            ]);
    }
}
