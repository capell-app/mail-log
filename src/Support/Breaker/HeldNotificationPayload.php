<?php

declare(strict_types=1);

namespace Capell\MailLog\Support\Breaker;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Notification as Notifications;
use Override;

/**
 * A notification held on one channel. The recipient is kept as a model identifier, as Laravel does
 * for queued notifications, and is loaded again on release.
 */
final class HeldNotificationPayload implements HeldOutboundMessagePayload
{
    use SerializesModels;

    public function __construct(
        public mixed $notifiable,
        public Notification $notification,
        public string $channel,
    ) {}

    #[Override]
    public function recipientAddresses(): array
    {
        $addresses = [];

        if (is_object($this->notifiable) && method_exists($this->notifiable, 'routeNotificationFor')) {
            $route = $this->notifiable->routeNotificationFor($this->channel, $this->notification);
            $addresses = is_array($route) ? $route : [$route];
        }

        if ($this->notifiable instanceof Model) {
            $addresses[] = $this->notifiable->getAttribute('email');
        }

        return array_values(array_filter($addresses, static fn (mixed $address): bool => is_string($address) && $address !== ''));
    }

    #[Override]
    public function deliver(): void
    {
        Notifications::sendNow($this->notifiable, $this->notification, [$this->channel]);
    }
}
