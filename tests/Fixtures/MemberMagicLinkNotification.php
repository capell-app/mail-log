<?php

declare(strict_types=1);

namespace Capell\MailLog\Tests\Fixtures;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The sign-in mail of a package that Mail Log does not know. */
final class MemberMagicLinkNotification extends Notification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Your sign-in link')->action('Sign in', 'https://example.test/sign-in');
    }
}
