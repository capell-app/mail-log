<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Data\MailProviderEventData;
use Capell\MailLog\Enums\MailSuppressionReason;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailSuppression;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Adds the recipients a complaint or permanent bounce names to the suppression list. Only
 * recipients the logged message actually went to are suppressed, so a provider event can never
 * suppress an address this site never mailed. When the provider names no recipient and the message
 * had exactly one, that one is suppressed. A recipient an administrator released is suppressed
 * again by a new event.
 *
 * @method static int run(MailLogEntry $entry, MailProviderEventData $event, MailSuppressionReason $reason)
 */
final class SuppressMailRecipientsAction
{
    use AsFake;
    use AsObject;

    public function handle(MailLogEntry $entry, MailProviderEventData $event, MailSuppressionReason $reason): int
    {
        $loggedHashes = $entry->recipients()->pluck('recipient_hash')->map(static fn (mixed $hash): string => is_string($hash) ? $hash : '')->filter()->values()->all();

        $hashes = $event->recipientHashes === []
            ? (count($loggedHashes) === 1 ? $loggedHashes : [])
            : array_values(array_intersect($event->recipientHashes, $loggedHashes));

        foreach (array_unique($hashes) as $hash) {
            MailSuppression::query()->updateOrCreate(
                ['recipient_hash' => $hash],
                [
                    'reason' => $reason,
                    'provider' => $event->provider,
                    'source_key' => $entry->source_key,
                    'suppressed_at' => $event->occurredAt,
                    'released_at' => null,
                    'released_by' => null,
                ],
            );
        }

        return count(array_unique($hashes));
    }
}
