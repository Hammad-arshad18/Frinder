<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class VerifyEmailCode extends Notification
{
    public function __construct(public string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your Frinder verification code')
            ->greeting("Hi {$notifiable->name},")
            ->line('Use this code to verify your email address:')
            ->line("**{$this->code}**")
            ->line('The code expires in 30 minutes. If you did not create a Frinder account, you can ignore this email.');
    }
}
