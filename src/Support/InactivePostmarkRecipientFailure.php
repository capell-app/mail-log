<?php

declare(strict_types=1);

namespace Capell\MailLog\Support;

use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Postmark refuses a send to an address it has marked inactive (a hard bounce, a spam complaint or
 * a manual suppression) with error code 406. That is a suppression, not a transport fault.
 */
final class InactivePostmarkRecipientFailure
{
    public static function matches(Throwable $throwable): bool
    {
        if (! $throwable instanceof TransportExceptionInterface) {
            return false;
        }

        if ($throwable instanceof HttpTransportException) {
            try {
                if (($throwable->getResponse()->toArray(false)['ErrorCode'] ?? null) === 406) {
                    return true;
                }
            } catch (Throwable) {
                // Postmark sometimes exposes the code only in the transport message.
            }
        }

        return preg_match('/\b(?:inactive|suppression)\b.*\bcode\s*406\b|\bcode\s*406\b.*\b(?:inactive|suppression)\b/i', $throwable->getMessage()) === 1;
    }
}
