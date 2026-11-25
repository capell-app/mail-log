<?php

declare(strict_types=1);

namespace Capell\MailLog\Console\Commands;

use Capell\MailLog\Actions\SyncOutboundMessageCatalogueAction;
use Illuminate\Console\Command;

final class DiscoverOutboundMessagesCommand extends Command
{
    protected $signature = 'capell:mail-log-discover';

    protected $description = 'List every email and notification class in installed code in the message catalogue. Safe to run again.';

    public function handle(): int
    {
        $added = SyncOutboundMessageCatalogueAction::run();

        $this->components->info((string) __('capell-mail-log::package.catalogue.discover_result', ['added' => $added]));

        return self::SUCCESS;
    }
}
