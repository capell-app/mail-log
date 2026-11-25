<?php

declare(strict_types=1);

namespace Capell\MailLog\Support;

use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * Turns transport error text into something safe to keep: email addresses, credentials and
 * authorisation values are removed and the result is cut to the configured length. Message
 * bodies never reach it because only exception messages and provider descriptions are passed in.
 */
final class MailErrorText
{
    public const int COLUMN_LENGTH = 500;

    private const string REDACTED = '[redacted]';

    public static function fromThrowable(Throwable $throwable): string
    {
        return self::sanitise(class_basename($throwable) . ': ' . $throwable->getMessage());
    }

    public static function sanitise(string $text): string
    {
        $patterns = [
            // URLs carrying user information, before the address pattern can mistake them for an address.
            '#(\w+://)[^/\s:@]+:[^/\s@]+@#' => '$1' . self::REDACTED . '@',
            // A display name in front of an angle-bracketed address names the person, so both go. An unquoted
            // name is taken as up to three words, which can remove a neighbouring word: privacy wins.
            '/(?:"[^"<>]*"|[^\s"<>,:;=()]+(?:[ \t]+[^\s"<>,:;=()]+){0,2})?\s*<[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}>/i' => self::REDACTED,
            // Any remaining email addresses.
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i' => self::REDACTED,
            // Authorization headers, with or without a scheme, then any remaining bearer or basic credential.
            '/\b(authorization)\b\s*[:=]\s*(?:(?:bearer|basic|token)\s+)?\S+/i' => '$1: ' . self::REDACTED,
            '/\b(bearer|basic)\s+(?!\[redacted\])\S+/i' => '$1 ' . self::REDACTED,
            // key=value or key: value pairs whose key names a secret.
            '/\b([\w\-]*(?:token|secret|password|passwd|api[_\-]?key|apikey|credential)[\w\-]*)\b(["\']?\s*[:=]\s*)("[^"]*"|\'[^\']*\'|\S+)/i' => '$1$2' . self::REDACTED,
        ];

        $clean = (string) preg_replace(array_keys($patterns), array_values($patterns), $text);
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));
        // The error column holds 500 characters, so a larger configured limit is capped to it.
        $limit = min(self::COLUMN_LENGTH, max(20, Config::integer('mail-log.error_max_length', self::COLUMN_LENGTH)));

        return mb_strlen($clean) > $limit ? mb_substr($clean, 0, $limit - 1) . '…' : $clean;
    }
}
