<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Support\InFlightMailRegistry;
use Capell\MailLog\Support\MailLogHeader;
use Illuminate\Mail\SentMessage;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Marks a row sent once the transport accepts the message, keeping the provider's message id.
 * Symfony's Postmark API transport replaces the id with Postmark's `MessageID` (the value its
 * webhooks report and its `X-PM-Message-Id` header carries); other transports keep the
 * `Message-ID` header value.
 *
 * @method static MailLogEntry|null run(SentMessage $sent, ?string $mailer = null)
 */
final class MarkMailSentAction
{
    use AsFake;
    use AsObject;

    public function handle(SentMessage $sent, ?string $mailer = null): ?MailLogEntry
    {
        $uuid = MailLogHeader::read($sent->getOriginalMessage());

        if ($uuid === null) {
            return null;
        }

        resolve(InFlightMailRegistry::class)->remove($uuid);

        $entry = MailLogEntry::query()->where('uuid', $uuid)->first();

        if (! $entry instanceof MailLogEntry) {
            return null;
        }

        $messageId = trim($sent->getMessageId());

        $entry->forceFill([
            'status' => $entry->status === MailLogStatus::Sending ? MailLogStatus::Sent : $entry->status,
            'sent_at' => now(),
            // A fallback records its own mailer before this runs; otherwise the configured mailer delivered it.
            'delivered_mailer' => $entry->delivered_mailer ?? ($mailer === null || $mailer === '' ? null : mb_substr($mailer, 0, 64)),
            'provider_message_id' => $messageId === '' ? null : mb_substr($messageId, 0, 191),
        ])->save();

        return $entry;
    }
}
