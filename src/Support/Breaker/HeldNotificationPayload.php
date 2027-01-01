<?php

declare(strict_types=1);

namespace Capell\MailLog\Support\Breaker;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Notification as Notifications;
use Override;

/**
 * A notification held on one channel. The recipient is kept as a model identifier, as Laravel does
 * for queued notifications, and is loaded again on release.
 */
final class HeldNotificationPayload implements HeldOutboundMessagePayload
{
    use SerializesModels;

    /** The language it was being written in when it was held. A message held before this was kept has none. */
    public ?string $locale = null;

    public function __construct(
        public mixed $notifiable,
        public Notification $notification,
        public string $channel,
    ) {
        $this->locale = App::getLocale();
    }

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
        $notification = clone $this->notification;

        if ($this->locale !== null) {
            $notification->locale($this->locale);
        }

        Notifications::sendNow($this->notifiable, $notification, [$this->channel]);
    }
}
