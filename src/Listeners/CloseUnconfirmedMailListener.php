<?php

declare(strict_types=1);

namespace Capell\MailLog\Listeners;

use Capell\MailLog\Actions\MarkUnconfirmedMailFailedAction;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A queued mail job either confirms its message or ends without doing so. When the job throws, the
 * exception explains the failure; when it finishes having swallowed the error (for example
 * middleware that drops Postmark's inactive-recipient refusal), the row is failed without detail.
 * Rows left over from an earlier job in the same worker are closed before the next job starts.
 */
final class CloseUnconfirmedMailListener
{
    public function handle(JobExceptionOccurred|JobProcessed|JobProcessing $event): void
    {
        try {
            MarkUnconfirmedMailFailedAction::run($event instanceof JobExceptionOccurred ? $event->exception : null);
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not close unconfirmed messages.', ['exception' => $throwable::class]);
        }
    }
}
