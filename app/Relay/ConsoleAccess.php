<?php

namespace App\Relay;

use App\Models\User;

/**
 * Who may use the console, as a ticket and an open connection remember it: a user with the password they had then.
 *
 * So both end when the user is disabled, and when they get a new password.
 */
class ConsoleAccess
{
    public static function grant(User $user): string
    {
        return $user->id.':'.hash_hmac('sha256', $user->getAuthPassword(), (string) config('app.key'));
    }

    /**
     * The grants that still count. Uses the database, so it is only for when a browser connects and for now and then.
     *
     * @param  list<string>  $grants
     * @return array<string, int> user ids by grant
     */
    public function check(array $grants): array
    {
        $ids = array_map(fn (string $grant): int => (int) $grant, $grants);
        $valid = User::query()->whereKey(array_unique($ids))->get()
            ->filter(fn (User $user): bool => $user->canSignIn())
            ->mapWithKeys(fn (User $user): array => [self::grant($user) => $user->id])
            ->all();

        return array_intersect_key($valid, array_flip($grants));
    }
}
