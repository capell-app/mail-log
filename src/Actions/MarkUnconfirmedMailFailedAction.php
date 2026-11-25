<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Support\InactivePostmarkRecipientFailure;
use Capell\MailLog\Support\InFlightMailRegistry;
use Capell\MailLog\Support\MailErrorText;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Closes every row the mailer took but never confirmed in this request or job. With the exception
 * that stopped the send, the row keeps its sanitised text, and a Postmark inactive-recipient refusal
 * is recorded as suppressed. Without one (the error was caught and handled elsewhere) the row is
 * failed with a plain explanation.
 *
 * @method static int run(?Throwable $throwable = null)
 */
final class MarkUnconfirmedMailFailedAction
{
    use AsFake;
    use AsObject;

    public function handle(?Throwable $throwable = null): int
    {
        $registry = resolve(InFlightMailRegistry::class);

        if ($registry->isEmpty()) {
            return 0;
        }

        $uuids = $registry->pull();
        $suppressed = $throwable instanceof Throwable && InactivePostmarkRecipientFailure::matches($throwable);

        return MailLogEntry::query()
            ->whereIn('uuid', $uuids)
            ->where('status', MailLogStatus::Sending)
            ->update([
                'status' => $suppressed ? MailLogStatus::Suppressed : MailLogStatus::Failed,
                'failed_at' => now(),
                'error' => $throwable instanceof Throwable
                    ? MailErrorText::fromThrowable($throwable)
                    : (string) __('capell-mail-log::package.errors.unconfirmed'),
                'updated_at' => now(),
            ]);
    }
}
