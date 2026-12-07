<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class AccountLink extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(private string $token, private bool $invitation)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $path = $this->invitation ? 'activate' : 'reset-password';
        $title = $this->invitation ? 'Activate your workspace account' : 'Reset your workspace password';
        $params = ['token' => $this->token];
        if (! $this->invitation) {
            $params['email'] = $notifiable->email;
        }

        return (new MailMessage)
            ->subject($title)
            ->line($title.' using the secure link below.')
            ->action($title, rtrim(config('app.url'), '/').'/'.$path.'#'.http_build_query($params, '', '&', PHP_QUERY_RFC3986))
            ->line('The link expires and can be used once.');
    }
}
