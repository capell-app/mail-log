<?php

declare(strict_types=1);

namespace Capell\MailLog\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The out-of-band alert that the circuit breaker held messages, sent by mail only when mail is not
 * the channel being held. The breaker never holds this notification itself.
 */
final class OutboundMessagesHeldNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $summary,
        public readonly string $url,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject((string) __('capell-mail-log::package.breaker.alert.title'))
            ->line($this->summary)
            ->line((string) __('capell-mail-log::package.breaker.alert.next_step'))
            ->action((string) __('capell-mail-log::package.breaker.alert.review'), $this->url);
    }
}
