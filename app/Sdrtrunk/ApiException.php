<?php

namespace App\Sdrtrunk;

use RuntimeException;

/**
 * sdrtrunk could not be reached or refused a request. The message is written for an administrator.
 */
class ApiException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $tokenRefused = false)
    {
        parent::__construct($message);
    }

    /**
     * Explains an HTTP status, from a request or from opening the WebSocket.
     *
     * @param  string|null  $title  of the problem document that sdrtrunk returns with an error
     * @param  string|null  $detail  of the same document, which explains a request that sdrtrunk can't carry out
     */
    public static function fromStatus(int $status, ?string $title = null, ?string $detail = null): self
    {
        return match (true) {
            $status === 401 => new self(__('sdrtrunk refused the API token. It may have been revoked or have expired.'), true),
            // sdrtrunk refuses a new account's token until someone signs in as the account and replaces its password
            $status === 403 && str_contains((string) $title, 'Password change') => new self(__('The sdrtrunk account still has its temporary password. Sign in to sdrtrunk’s web page as that account and set a password, then try again.'), true),
            $status === 403 => new self(__('The API token is missing a permission. It needs playlist.read, events.read and audio.listen, and playlist.write to edit talkgroups.'), true),
            $status === 412 => new self(__('It was changed in sdrtrunk in the meantime. Reload to see the change, then try again.')),
            in_array($status, [400, 409, 413, 428, 503], true) && filled($detail) => new self(__('sdrtrunk answered: :detail', ['detail' => $detail])),
            $status === 404 => new self(__('This address answered, but not with sdrtrunk’s web API. Version 1.1.0 and earlier don’t have it.')),
            default => new self(__('sdrtrunk answered with an unexpected error (HTTP :status).', ['status' => $status])),
        };
    }
}
