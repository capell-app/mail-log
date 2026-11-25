<?php

declare(strict_types=1);

namespace Capell\MailLog\Support\Breaker;

/**
 * Proves a mail message really comes from a notification. `__laravel_notification` is ordinary view
 * data, so code sending raw mail can set it to skip the check or pose as a password reset. A token
 * is issued when `NotificationSending` lets a mail notification through, spent by the one
 * `MessageSending` it produces, and cleared when the notification finishes.
 */
final class NotificationMailTokens
{
    /** @var array<string, int> */
    private array $tokens = [];

    public function issue(string $notificationClass): void
    {
        $this->tokens[$notificationClass] = ($this->tokens[$notificationClass] ?? 0) + 1;
    }

    public function spend(string $notificationClass): bool
    {
        if (($this->tokens[$notificationClass] ?? 0) < 1) {
            return false;
        }

        $this->tokens[$notificationClass]--;

        return true;
    }

    public function clear(string $notificationClass): void
    {
        unset($this->tokens[$notificationClass]);
    }
}
