<?php

declare(strict_types=1);

namespace Capell\MailLog\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class MailLogTestNotification extends Notification
{
    use Queueable;

    public function __construct(private readonly string $subject = 'Your sign-in code') {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->subject)
            ->line('Body text the log must never store: 4F7Q-SECRET-CODE.');
    }
}
