<?php

declare(strict_types=1);

namespace Capell\MailLog\Tests\Fixtures;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\App;

/** Says in its subject which language it was written in. */
final class MailLogGreetingNotification extends Notification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Written in ' . App::getLocale())->line('Hello');
    }
}
