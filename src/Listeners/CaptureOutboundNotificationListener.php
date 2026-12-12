<?php

declare(strict_types=1);

namespace Capell\MailLog\Listeners;

use Capell\Core\Contracts\Messaging\OutboundMessageCatalogue;
use Capell\MailLog\Actions\CaptureOutboundMessageAction;
use Capell\MailLog\Actions\ResolveOutboundMessageSourceAction;
use Capell\MailLog\Support\Breaker\HeldNotificationPayload;
use Capell\MailLog\Support\Breaker\NotificationMailTokens;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Catalogues a notification on every channel (mail, SMS, Slack, broadcast, database or a custom
 * channel class). Only the notification class and the channel name are read; nothing about the
 * recipient or the message content is touched.
 *
 * `NotificationSending` is fired with `until()`: false cancels the send, and any other non-null
 * value would stop later listeners, so an allowed send returns null.
 *
 * The send count is written after the caller's transaction commits. A notification sent inside a
 * transaction would otherwise hold the source row's lock until the caller commits, serialising every
 * worker sending that notification, and a lock or snapshot conflict on the row would end the
 * caller's transaction under it after the message had already gone.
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

            $sent = $event instanceof NotificationSent;
            DB::afterCommit(function () use ($sent, $source): void {
                try {
                    if ($sent) {
                        $this->catalogue->markSent($source);
                    } else {
                        $this->catalogue->observe($source);
                    }
                } catch (Throwable $throwable) {
                    self::warn($throwable);
                }
            });
        } catch (Throwable $throwable) {
            self::warn($throwable);
        }

        return null;
    }

    /** The driver error code says which failure it was (a deadlock, a snapshot conflict, a missing table) without any data. */
    private static function warn(Throwable $throwable): void
    {
        Log::warning('Mail log could not catalogue a notification.', [
            'exception' => $throwable::class,
            'code' => $throwable instanceof QueryException ? ($throwable->errorInfo[1] ?? $throwable->getCode()) : $throwable->getCode(),
        ]);
    }
}
