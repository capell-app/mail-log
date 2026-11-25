<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Support\MailErrorText;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Notes on a log row that the configured mailer refused the message and the fallback was tried,
 * and, once the fallback accepts it, which mailer delivered it. Recording never stops the resend.
 *
 * @method static void run(?string $uuid, string $primary, string $fallback, Throwable $reason, bool $delivered)
 */
final class RecordMailFallbackAction
{
    use AsFake;
    use AsObject;

    public function handle(?string $uuid, string $primary, string $fallback, Throwable $reason, bool $delivered): void
    {
        if ($uuid === null) {
            return;
        }

        try {
            MailLogEntry::query()->where('uuid', $uuid)->update($delivered
                ? ['delivered_mailer' => mb_substr($fallback, 0, 64)]
                : [
                    'fallback_from' => mb_substr($primary, 0, 64),
                    'fallback_reason' => MailErrorText::fromThrowable($reason),
                ]);
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not record a mail fallback.', ['exception' => $throwable::class]);
        }
    }
}
