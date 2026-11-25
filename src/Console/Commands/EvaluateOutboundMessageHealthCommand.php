<?php

declare(strict_types=1);

namespace Capell\MailLog\Console\Commands;

use Capell\MailLog\Actions\EvaluateOutboundMessageHealthAction;
use Illuminate\Console\Command;

final class EvaluateOutboundMessageHealthCommand extends Command
{
    protected $signature = 'capell:mail-log-health';

    protected $description = 'Check each message source against its bounce, complaint, failure and silence limits and tell administrators about changes.';

    public function handle(): int
    {
        $result = EvaluateOutboundMessageHealthAction::run();

        $this->components->info((string) __('capell-mail-log::package.source_health.command_result', $result));

        return self::SUCCESS;
    }
}
