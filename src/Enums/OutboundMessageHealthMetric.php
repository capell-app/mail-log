<?php

declare(strict_types=1);

namespace Capell\MailLog\Enums;

/** What a message source is watched for. */
enum OutboundMessageHealthMetric: string
{
    case Bounce = 'bounce_rate';
    case Complaint = 'complaint_rate';
    case Failure = 'failure_rate';
    case Silence = 'silence_hours';

    public function label(): string
    {
        return (string) __('capell-mail-log::package.source_health.metrics.' . $this->value);
    }

    /** Rates are percentages; silence is a number of hours. */
    public function isRate(): bool
    {
        return $this !== self::Silence;
    }
}
