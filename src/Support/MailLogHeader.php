<?php

declare(strict_types=1);

namespace Capell\MailLog\Support;

use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\RawMessage;

/**
 * Carries a log row's id on the message between Laravel's MessageSending and MessageSent events.
 * The value is a random UUID, so it tells a recipient nothing.
 */
final class MailLogHeader
{
    public const string NAME = 'X-Capell-Mail-Log';

    public static function attach(Email $message, string $uuid): void
    {
        $message->getHeaders()->remove(self::NAME);
        $message->getHeaders()->addTextHeader(self::NAME, $uuid);
    }

    public static function read(?RawMessage $message): ?string
    {
        if (! $message instanceof Email) {
            return null;
        }

        $header = $message->getHeaders()->get(self::NAME);

        if (! $header instanceof UnstructuredHeader) {
            return null;
        }

        $value = trim($header->getValue());

        return $value === '' ? null : $value;
    }
}
