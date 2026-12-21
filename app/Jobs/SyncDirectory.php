<?php

namespace App\Jobs;

use App\Actions\Instances\SyncTalkgroups;
use App\Models\Instance;
use App\Sdrtrunk\ApiException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Copies an sdrtrunk's aliases into the talkgroup directory.
 */
class SyncDirectory implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct(public string $instanceId) {}

    public function uniqueId(): string
    {
        return $this->instanceId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->instanceId))->releaseAfter(5)->expireAfter(180)];
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 30, 60];
    }

    public function handle(SyncTalkgroups $syncTalkgroups): void
    {
        $instance = Instance::query()->where('enabled', true)->find($this->instanceId);

        if ($instance === null) {
            return;
        }

        try {
            $syncTalkgroups->sync($instance);
        } catch (ApiException $e) {
            // Trying again won't help a refused token. The relay reports it, and syncs when it next connects.
            if (! $e->tokenRefused) {
                throw $e;
            }
        }
    }
}
