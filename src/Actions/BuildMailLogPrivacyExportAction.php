<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\Core\Data\Privacy\PrivacySubject;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Lists the messages sent to a person: what was sent, when and what happened to it. Internal
 * identifiers, hashes and the provider's message id are left out.
 *
 * @method static array<string, mixed> run(PrivacySubject $subject)
 */
final class BuildMailLogPrivacyExportAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array<string, mixed>
     */
    public function handle(PrivacySubject $subject): array
    {
        $hashes = ResolveMailLogSubjectHashesAction::run($subject);

        if ($hashes === []) {
            return [];
        }

        $messages = MailLogEntry::query()
            ->whereHas('recipients', static fn (Builder $query): Builder => $query->whereIn('recipient_hash', $hashes))
            ->with(['recipients' => static fn ($query) => $query->whereIn('recipient_hash', $hashes)])
            ->oldest('created_at')
            ->oldest('id')
            ->get()
            ->map(static fn (MailLogEntry $entry): array => [
                'subject' => $entry->subject,
                'sent_by' => $entry->sourceClass(),
                'mailer' => $entry->mailer,
                'received_as' => $entry->recipients->map(static fn (MailLogRecipient $recipient): string => $recipient->kind->value)->unique()->values()->all(),
                'status' => $entry->status->value,
                'created_at' => $entry->created_at?->toIso8601String(),
                'sent_at' => $entry->sent_at?->toIso8601String(),
                'delivered_at' => $entry->delivered_at?->toIso8601String(),
                'bounced_at' => $entry->bounced_at?->toIso8601String(),
                'complained_at' => $entry->complained_at?->toIso8601String(),
                'failed_at' => $entry->failed_at?->toIso8601String(),
                'error' => $entry->error,
            ])
            ->values()
            ->all();

        return $messages === [] ? [] : ['mail_log' => $messages];
    }
}
