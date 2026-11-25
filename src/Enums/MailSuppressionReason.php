<?php

declare(strict_types=1);

namespace Capell\MailLog\Enums;

enum MailSuppressionReason: string
{
    case HardBounce = 'bounce';
    case Complaint = 'complaint';
}
