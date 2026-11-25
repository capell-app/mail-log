<?php

declare(strict_types=1);

namespace Capell\MailLog\Console\Commands;

use Capell\MailLog\Actions\PurgeMailLogAction;
use Illuminate\Console\Command;

final class PruneMailLogCommand extends Command
{
    protected $signature = 'capell:mail-log-prune';

    protected $description = 'Delete mail log rows older than the retention setting and fail messages the mailer never confirmed.';

    public function handle(): int
    {
        $result = PurgeMailLogAction::run();

        $this->components->info((string) __('capell-mail-log::package.prune.result', [
            'deleted' => $result->deleted,
            'unconfirmed' => $result->markedUnconfirmed,
        ]));

        return self::SUCCESS;
    }
}
