<?php

declare(strict_types=1);

namespace Capell\MailLog\Data;

final readonly class MailLogSettingsData
{
    public function __construct(
        public bool $enabled,
        public int $retentionDays,
    ) {}
}
