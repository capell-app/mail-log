<?php

declare(strict_types=1);

namespace Capell\MailLog\Enums;

/**
 * The provider events the log acts on, in the provider-neutral form every webhook is reduced to.
 */
enum MailProviderEventType: string
{
    case Delivered = 'delivered';
    case Bounced = 'bounced';
    case Complained = 'complained';
    case Opened = 'opened';
    case Clicked = 'clicked';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $type): string => $type->value, self::cases());
    }

    public function isEngagement(): bool
    {
        return $this === self::Opened || $this === self::Clicked;
    }

    public function status(): ?MailLogStatus
    {
        return match ($this) {
            self::Delivered => MailLogStatus::Delivered,
            self::Bounced => MailLogStatus::Bounced,
            self::Complained => MailLogStatus::Complained,
            self::Opened, self::Clicked => null,
        };
    }
}
