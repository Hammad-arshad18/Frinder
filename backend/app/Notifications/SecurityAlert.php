<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Emails the account owner when something security-relevant happens, so a takeover gets noticed. */
class SecurityAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public const PASSWORD_CHANGED = 'password_changed';

    public const NEW_LOGIN = 'new_login';

    public function __construct(public string $event, public ?string $device = null) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = new MailMessage;

        if ($this->event === self::PASSWORD_CHANGED) {
            return $mail
                ->subject('Your Frinder password was changed')
                ->line('The password for your Frinder account was just changed, and every other device was signed out.')
                ->line('If that was you, there is nothing else to do.')
                ->line('If it wasn\'t, open Frinder, choose "Forgot password" on the login screen and set a new one straight away.');
        }

        return $mail
            ->subject('New sign-in to your Frinder account')
            ->line('Your Frinder account was just signed in to on '.($this->device ?: 'a new device').'.')
            ->line('If that was you, there is nothing else to do.')
            ->line('If it wasn\'t, open Frinder, go to Settings, then Security, sign out of the other devices and change your password.');
    }
}
