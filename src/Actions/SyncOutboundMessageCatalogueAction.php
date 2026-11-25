<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\Core\Actions\Messaging\DiscoverOutboundMessageSourcesAction;
use Capell\Core\Contracts\Messaging\OutboundMessageCatalogue;
use Capell\MailLog\Catalogue\EloquentOutboundMessageCatalogue;
use Capell\MailLog\Models\OutboundMessageSource;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Lists every Mailable and Notification in installed code in the catalogue, so a message shows up
 * before it is ever sent. Safe to run any number of times.
 *
 * The first run on an empty catalogue is the baseline: what was already installed is recorded as
 * reviewed and nobody is notified. After that, a source that appears (a new package, an upgrade)
 * is New and administrators are told once.
 *
 * @method static int run()
 */
final class SyncOutboundMessageCatalogueAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly OutboundMessageCatalogue $catalogue,
    ) {}

    /** @return int how many sources were added */
    public function handle(): int
    {
        $baseline = OutboundMessageSource::query()->doesntExist();
        $added = [];

        foreach (DiscoverOutboundMessageSourcesAction::run() as $source) {
            if ($this->catalogue->discover($source)) {
                $added[] = $source;
            }
        }

        if (! $this->catalogue instanceof EloquentOutboundMessageCatalogue) {
            return count($added);
        }

        foreach ($added as $source) {
            $row = $this->catalogue->find($source);

            if (! $row instanceof OutboundMessageSource) {
                continue;
            }

            if ($baseline) {
                $row->forceFill(['reviewed_at' => now()])->save();
            } elseif ($row->isNew()) {
                NotifyAdminsOfNewOutboundMessageAction::run($row);
            }
        }

        return count($added);
    }
}
