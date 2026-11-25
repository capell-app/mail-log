<?php

declare(strict_types=1);

namespace Capell\MailLog\Console\Commands;

use Capell\MailLog\Actions\UpdateOutboundMessageBaselinesAction;
use Illuminate\Console\Command;

final class UpdateOutboundMessageBaselinesCommand extends Command
{
    protected $signature = 'capell:mail-log-breaker-baselines';

    protected $description = "Learn each message source's usual hourly rate for the circuit breaker.";

    public function handle(): int
    {
        $this->components->info((string) __('capell-mail-log::package.breaker.baselines_updated', ['count' => UpdateOutboundMessageBaselinesAction::run()]));

        return self::SUCCESS;
    }
}
