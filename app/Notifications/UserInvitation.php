<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class UserInvitation extends Notification
{
    /**
     * Create a new notification instance.
     *
     * @param  string  $token  invitation password broker token
     */
    public function __construct(public string $token)
    {
        //
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(User $notifiable): MailMessage
    {
        $url = route('invitation.accept', [
            'token' => $this->token,
            'email' => $notifiable->email,
        ]);

        $days = (int) ceil(config('auth.passwords.invitations.expire') / 1440);

        return (new MailMessage)
            ->subject(__('You have been invited to :app', ['app' => config('app.name')]))
            ->line(__('An account has been created for you on :app.', ['app' => config('app.name')]))
            ->action(__('Set your password'), $url)
            ->line(trans_choice('This link expires in :count day.|This link expires in :count days.', $days, ['count' => $days]));
    }
}
