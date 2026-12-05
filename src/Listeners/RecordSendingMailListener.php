<?php

declare(strict_types=1);

namespace Capell\MailLog\Listeners;

use Capell\Core\Data\Messaging\OutboundMessageSourceData;
use Capell\Core\Enums\Messaging\OutboundMessageKind;
use Capell\MailLog\Actions\CaptureOutboundMessageAction;
use Capell\MailLog\Actions\RecordOutgoingMailAction;
use Capell\MailLog\Actions\ResolveOutboundMessageSourceAction;
use Capell\MailLog\Support\Breaker\HeldMailPayload;
use Capell\MailLog\Support\Breaker\NotificationMailTokens;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Logging must never stop mail; only the circuit breaker may hold it, and held mail is logged when
 * it is released. A failure here is written to the application log, by exception class and throw site only, and
 * the message is sent unlogged. It is not reported through the exception handler,
 * whose own mail would arrive back here.
 *
 * Laravel fires this event with `until()`: returning false cancels the message, and any other
 * non-null value would stop later listeners, so an allowed message returns null.
 */
final class RecordSendingMailListener
{
    public function __construct(
        private readonly NotificationMailTokens $tokens,
    ) {}

    public function handle(MessageSending $event): ?bool
    {
        $allowed = true;

        try {
            $source = ResolveOutboundMessageSourceAction::run($event->data);
            $fromNotification = $source->kind === OutboundMessageKind::Notification
                && $source->sourceClass !== null
                && $this->tokens->spend($source->sourceClass);

            // Mail built by a notification was captured, with its channel, at NotificationSending. Class
            // names in mail data are only trusted when Laravel's own paths could have set them.
            if (! $fromNotification) {
                $source = $this->verified($source);
                $message = $event->message;
                $data = $event->data;
                $allowed = CaptureOutboundMessageAction::run($source, static fn (): HeldMailPayload => HeldMailPayload::fromSending($message, $data));
            }

            // A held message is logged when it is released and actually sent.
            if ($allowed) {
                RecordOutgoingMailAction::run($event->message, $event->data, $source);
            }
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not record an outgoing message.', ['exception' => $throwable::class, 'at' => basename($throwable->getFile()) . ':' . $throwable->getLine()]);
        }

        return $allowed ? null : false;
    }

    private function verified(OutboundMessageSourceData $source): OutboundMessageSourceData
    {
        $genuineMailable = $source->kind === OutboundMessageKind::Mailable
            && $source->sourceClass !== null
            && is_subclass_of($source->sourceClass, Mailable::class);

        return $genuineMailable ? $source : OutboundMessageSourceData::unattributed('mail');
    }
}
