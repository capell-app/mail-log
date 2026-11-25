<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Data\PostmarkMailEventData;
use Capell\MailLog\Models\MailLogEntry;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Applies a verified Postmark event to the row with the same Postmark message id, through the
 * same rules as every other provider (see ApplyMailProviderEventAction).
 *
 * @method static MailLogEntry|null run(PostmarkMailEventData $event)
 */
final class ApplyPostmarkMailEventAction
{
    use AsFake;
    use AsObject;

    public function handle(PostmarkMailEventData $event): ?MailLogEntry
    {
        return ApplyMailProviderEventAction::run($event->toProviderEvent());
    }
}
