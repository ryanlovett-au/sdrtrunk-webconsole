<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword as BaseNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Sent from the queue. Otherwise the time that it takes tells that the address has an account.
 */
class ResetPassword extends BaseNotification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
}
