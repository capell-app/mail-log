<?php

declare(strict_types=1);

namespace Capell\MailLog\Manifest;

use Capell\Core\Contracts\Extensions\ExtensionContribution;

final class MailLogConsoleCommandsContribution implements ExtensionContribution
{
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }
}
