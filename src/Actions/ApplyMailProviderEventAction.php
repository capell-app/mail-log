<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Data\MailProviderEventData;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Enums\MailProviderEventType;
use Capell\MailLog\Enums\MailSuppressionReason;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Support\MailErrorText;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Applies a verified provider event (Postmark, Mailgun, SES or Resend) to the row with the same
 * provider message id. Each outcome keeps its own timestamp, and the status only moves forward
 * (see MailLogStatus::rank()), so a late delivery report never hides an earlier bounce. Safe to
 * repeat.
 *
 * A complaint or a permanent bounce also suppresses the recipients the message went to. Opens and
 * clicks only count for a source an administrator switched them on for, and never for sign-in or
 * security mail; they keep a first time and a count and nothing about who or where.
 *
 * @method static MailLogEntry|null run(MailProviderEventData $event)
 */
final class ApplyMailProviderEventAction
{
    use AsFake;
    use AsObject;

    public function handle(MailProviderEventData $event): ?MailLogEntry
    {
        $entry = $this->entryFor($event->messageId);

        if (! $entry instanceof MailLogEntry) {
            // Mail sent before the log existed, or by another application on the same provider account.
            return null;
        }

        if ($event->type->isEngagement()) {
            return $this->recordEngagement($entry, $event);
        }

        $status = $event->type->status();

        if (! $status instanceof MailLogStatus) {
            return $entry;
        }

        $attributes = [match ($event->type) {
            MailProviderEventType::Delivered => 'delivered_at',
            MailProviderEventType::Bounced => 'bounced_at',
            default => 'complained_at',
        } => $event->occurredAt];

        // The reason travels with the status, so a later, weaker outcome never relabels a stronger one.
        if ($status->rank() >= $entry->status->rank()) {
            $attributes['status'] = $status;

            if ($status !== MailLogStatus::Delivered) {
                $attributes['error'] = $this->reason($event);
            }
        }

        $entry->forceFill($attributes)->save();

        if ($event->type === MailProviderEventType::Complained) {
            SuppressMailRecipientsAction::run($entry, $event, MailSuppressionReason::Complaint);
        } elseif ($event->type === MailProviderEventType::Bounced && $event->permanent) {
            SuppressMailRecipientsAction::run($entry, $event, MailSuppressionReason::HardBounce);
        }

        return $entry;
    }

    private function entryFor(string $messageId): ?MailLogEntry
    {
        $bare = trim($messageId, " <>\t\n\r");

        // Mailgun's API returns the id wrapped in angle brackets and its webhooks do not.
        return MailLogEntry::query()
            ->whereIn('provider_message_id', array_unique([$messageId, $bare, '<' . $bare . '>']))
            ->first();
    }

    private function recordEngagement(MailLogEntry $entry, MailProviderEventData $event): MailLogEntry
    {
        $source = $entry->source_key === null ? null : OutboundMessageSource::query()->where('source_key', $entry->source_key)->first();

        if (! $source instanceof OutboundMessageSource || ! $source->recordsEngagement()) {
            return $entry;
        }

        [$count, $at] = $event->type === MailProviderEventType::Opened ? ['open_count', 'opened_at'] : ['click_count', 'clicked_at'];

        $entry->increment($count);

        if ($entry->{$at} === null) {
            $entry->forceFill([$at => $event->occurredAt])->save();
        }

        return $entry;
    }

    private function reason(MailProviderEventData $event): string
    {
        $parts = array_filter([
            $event->type === MailProviderEventType::Complained
                ? (string) __('capell-mail-log::package.errors.spam_complaint')
                : $event->bounceType,
            $event->inactive ? (string) __('capell-mail-log::package.errors.inactive') : null,
            $event->description,
        ], static fn (?string $part): bool => is_string($part) && trim($part) !== '');

        return MailErrorText::sanitise(implode(' — ', $parts));
    }
}
