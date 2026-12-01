<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ResetPasswordCode extends Notification
{
    public function __construct(public string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $link = 'frinder://reset-password?'.http_build_query([
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);

        return (new MailMessage)
            ->subject('Reset your Frinder password')
            ->line('Tap the button on your phone to choose a new password.')
            ->action('Reset password', $link)
            ->line('Or paste this code into the app: '.$this->token)
            ->line('The link expires in 60 minutes. If you did not ask for this, no action is needed.');
    }
}
