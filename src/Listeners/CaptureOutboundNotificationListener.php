<?php

declare(strict_types=1);

namespace Capell\MailLog\Listeners;

use Capell\Core\Contracts\Messaging\OutboundMessageCatalogue;
use Capell\MailLog\Actions\CaptureOutboundMessageAction;
use Capell\MailLog\Actions\ResolveOutboundMessageSourceAction;
use Capell\MailLog\Support\Breaker\HeldNotificationPayload;
use Capell\MailLog\Support\Breaker\NotificationMailTokens;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Catalogues a notification on every channel (mail, SMS, Slack, broadcast, database or a custom
 * channel class). Only the notification class and the channel name are read; nothing about the
 * recipient or the message content is touched.
 *
 * `NotificationSending` is fired with `until()`: false cancels the send, and any other non-null
 * value would stop later listeners, so an allowed send returns null.
 */
final class CaptureOutboundNotificationListener
{
    public function __construct(
        private readonly OutboundMessageCatalogue $catalogue,
        private readonly NotificationMailTokens $tokens,
    ) {}

    public function handle(NotificationSending|NotificationSent|NotificationFailed $event): ?bool
    {
        try {
            $source = ResolveOutboundMessageSourceAction::forNotification($event->notification::class, $event->channel);

            if ($event instanceof NotificationSending) {
                $notifiable = $event->notifiable;
                $notification = $event->notification;
                $channel = $event->channel;

                $allowed = CaptureOutboundMessageAction::run(
                    $source,
                    static fn (): HeldNotificationPayload => new HeldNotificationPayload($notifiable, $notification, $channel),
                );

                // The mail this notification is about to build was checked here, not again at MessageSending.
                if ($allowed && $channel === 'mail') {
                    $this->tokens->issue($notification::class);
                }

                return $allowed ? null : false;
            }

            if ($event->channel === 'mail') {
                $this->tokens->clear($event->notification::class);
            }

            if ($event instanceof NotificationSent) {
                $this->catalogue->markSent($source);
            } else {
                $this->catalogue->observe($source);
            }
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not catalogue a notification.', ['exception' => $throwable::class]);
        }

        return null;
    }
}
