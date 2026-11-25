<?php

declare(strict_types=1);

namespace Capell\MailLog\Listeners;

use Capell\Core\Contracts\Messaging\OutboundMessageCatalogue;
use Capell\MailLog\Actions\MarkMailSentAction;
use Capell\MailLog\Actions\ResolveOutboundMessageSourceAction;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RecordSentMailListener
{
    public function __construct(
        private readonly OutboundMessageCatalogue $catalogue,
    ) {}

    public function handle(MessageSent $event): void
    {
        try {
            MarkMailSentAction::run($event->sent, is_string($event->data['mailer'] ?? null) ? $event->data['mailer'] : null);
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not record a sent message.', ['exception' => $throwable::class]);
        }

        // A notification's mail is counted once, by NotificationSent.
        if (isset($event->data['__laravel_notification'])) {
            return;
        }

        try {
            $this->catalogue->markSent(ResolveOutboundMessageSourceAction::run($event->data));
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not count a sent message.', ['exception' => $throwable::class]);
        }
    }
}
