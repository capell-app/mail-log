<?php

declare(strict_types=1);

namespace Capell\MailLog\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;
use Override;

/**
 * Where an outgoing message has got to.
 *
 * Sending: handed to the mailer, which has not yet confirmed it. Sent: the mail transport accepted
 * it (for Postmark, Postmark's API accepted it and returned a message id). Delivered, bounced and
 * complained come from the provider's webhook. Failed: the transport raised an error, or never
 * confirmed the send. Suppressed: the provider refused the send because the recipient is inactive.
 */
enum MailLogStatus: string implements HasColor, HasLabel
{
    case Sending = 'sending';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Bounced = 'bounced';
    case Complained = 'complained';
    case Failed = 'failed';
    case Suppressed = 'suppressed';

    #[Override]
    public function getLabel(): string
    {
        return (string) __('capell-mail-log::package.status.' . $this->value);
    }

    #[Override]
    public function getColor(): string
    {
        return match ($this) {
            self::Sending => 'gray',
            self::Sent => 'info',
            self::Delivered => 'success',
            self::Bounced, self::Complained, self::Failed => 'danger',
            self::Suppressed => 'warning',
        };
    }

    /**
     * A provider webhook may arrive out of order: a late delivery report must never hide a bounce
     * or complaint that was already recorded.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Sending => 0,
            self::Sent, self::Failed, self::Suppressed => 1,
            self::Delivered => 2,
            self::Bounced => 3,
            self::Complained => 4,
        };
    }
}
