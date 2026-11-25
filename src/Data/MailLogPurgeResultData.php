<?php

declare(strict_types=1);

namespace Capell\MailLog\Data;

final readonly class MailLogPurgeResultData
{
    public function __construct(
        public int $deleted,
        public int $markedUnconfirmed,
    ) {}
}
