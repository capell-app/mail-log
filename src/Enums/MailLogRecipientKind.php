<?php

declare(strict_types=1);

namespace Capell\MailLog\Enums;

enum MailLogRecipientKind: string
{
    case To = 'to';
    case Cc = 'cc';
    case Bcc = 'bcc';
}
