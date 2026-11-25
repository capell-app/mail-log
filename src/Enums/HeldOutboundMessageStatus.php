<?php

declare(strict_types=1);

namespace Capell\MailLog\Enums;

enum HeldOutboundMessageStatus: string
{
    case Held = 'held';
    // Claimed by a release and being sent; never picked up again, so a crash cannot send it twice.
    case Sending = 'sending';
    case Released = 'released';
    case Discarded = 'discarded';
}
