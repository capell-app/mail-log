<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Enums\HeldOutboundMessageStatus;
use Capell\MailLog\Models\OutboundHeldMessage;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Discards held messages: they are never sent and their content is deleted. The row stays, so the
 * record of what was stopped and who decided remains. A message claimed by a release (Sending) is left
 * alone unless the caller says the release is dead: retention and privacy erasure pass that for a row
 * whose process crashed mid-send. It is discarded, never sent again.
 *
 * @method static int run(iterable<int> $ids, ?Authenticatable $user = null, bool $includeSending = false)
 */
final class DiscardHeldOutboundMessagesAction
{
    use AsFake;
    use AsObject;

    /** @param  iterable<int>  $ids */
    public function handle(iterable $ids, ?Authenticatable $user = null, bool $includeSending = false): int
    {
        $ids = array_map(intval(...), is_array($ids) ? $ids : iterator_to_array($ids, false));

        return OutboundHeldMessage::query()
            ->whereKey($ids)
            ->whereIn('status', $includeSending ? [HeldOutboundMessageStatus::Held, HeldOutboundMessageStatus::Sending] : [HeldOutboundMessageStatus::Held])
            ->update([
                'status' => HeldOutboundMessageStatus::Discarded,
                'payload' => null,
                'recipient_hashes' => null,
                'decided_at' => CarbonImmutable::now(),
                'decided_by' => $user?->getAuthIdentifier(),
                'updated_at' => CarbonImmutable::now(),
            ]);
    }
}
