<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the old address of an account that it has another one now, in case that wasn't its owner.
 */
class EmailAddressChanged extends Notification
{
    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Your email address on :app was changed', ['app' => config('app.name')]))
            ->line(__('The account on :app that used this email address now has another one.', ['app' => config('app.name')]))
            ->line(__('If you did not change it, tell an administrator straight away.'));
    }
}
