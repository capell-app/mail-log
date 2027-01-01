<?php

declare(strict_types=1);

namespace Capell\MailLog\Support;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Config;

/**
 * Sign-in and security mail: password resets, address verification, one-time codes, two-factor and
 * magic links. These are never tracked for opens or clicks, and a spam complaint about other mail
 * never stops them. Matched by configured class (and its subclasses) and by class name, so a
 * package's own reset or code mail is covered without listing it.
 */
final class SecurityMessageSources
{
    private const string NAME_PATTERN = '/(password|reset|verif|login|signin|sign-in|otp|one-?time|passcode|two-?factor|2fa|magic-?link|confirm-?address|security|authentication)/i';

    public static function isSecurity(?string $class): bool
    {
        if ($class === null || trim($class) === '') {
            return false;
        }

        foreach (self::configured() as $security) {
            if (strcasecmp(ltrim($security, '\\'), ltrim($class, '\\')) === 0 || (class_exists($class) && is_subclass_of($class, $security))) {
                return true;
            }
        }

        return preg_match(self::NAME_PATTERN, class_basename($class)) === 1;
    }

    /**
     * @return list<string>
     */
    private static function configured(): array
    {
        $lists = [
            [ResetPassword::class, VerifyEmail::class],
            (array) Config::get('mail-log.engagement.security_sources', []),
            (array) Config::get('mail-log.breaker.security_critical_sources', []),
        ];

        return array_values(array_filter(array_merge(...$lists), is_string(...)));
    }
}
