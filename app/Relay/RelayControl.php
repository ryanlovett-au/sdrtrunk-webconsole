<?php

namespace App\Relay;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * How the rest of the app talks to the relay process.
 */
class RelayControl
{
    public const string INSTANCES_CHANGED = 'instances_changed';

    public const string STOP = 'stop';

    public const string DISCONNECT_USER = 'disconnect_user';

    public const float HEARTBEAT_INTERVAL = 15;

    private const string HEARTBEAT_KEY = 'relay:heartbeat';

    /**
     * Tell the relay to read the instances and their talkgroups again.
     */
    public function instancesChanged(): void
    {
        try {
            $this->publish(self::INSTANCES_CHANGED);
        } catch (Throwable $e) {
            // The relay also reads the instances every minute, so the change still arrives
            report($e);
        }
    }

    /**
     * Tell the relay to end a user's console connections, after the user was disabled or got a new password.
     */
    public function disconnectUser(User $user): void
    {
        try {
            $this->publish(self::DISCONNECT_USER, ['user_id' => $user->id]);
        } catch (Throwable $e) {
            // The relay also checks its users every minute, so they are still cut off
            report($e);
        }
    }

    /**
     * Tell the relay to end, so that its process manager starts it again.
     */
    public function restart(): void
    {
        $this->publish(self::STOP);
    }

    /**
     * Called by the relay to show that it is running.
     */
    public function beat(): void
    {
        Cache::put(self::HEARTBEAT_KEY, true, (int) (self::HEARTBEAT_INTERVAL * 3));
    }

    /**
     * Called by the relay when it stops.
     */
    public function stopped(): void
    {
        Cache::forget(self::HEARTBEAT_KEY);
    }

    public function isRunning(): bool
    {
        return Cache::has(self::HEARTBEAT_KEY);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function publish(string $type, array $data = []): void
    {
        Redis::publish(config('relay.redis_channel'), (string) json_encode(['type' => $type] + $data));
    }
}
