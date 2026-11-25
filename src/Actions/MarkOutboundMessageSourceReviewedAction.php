<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Models\OutboundMessageSource;
use Illuminate\Contracts\Auth\Authenticatable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Clears a source's New status once an administrator has checked it is expected.
 *
 * @method static OutboundMessageSource run(OutboundMessageSource $source, ?Authenticatable $reviewer = null)
 */
final class MarkOutboundMessageSourceReviewedAction
{
    use AsFake;
    use AsObject;

    public function handle(OutboundMessageSource $source, ?Authenticatable $reviewer = null): OutboundMessageSource
    {
        if (! $source->isNew()) {
            return $source;
        }

        $key = $reviewer?->getAuthIdentifier();

        $source->forceFill([
            'reviewed_at' => now(),
            'reviewed_by' => is_int($key) || (is_string($key) && ctype_digit($key)) ? (int) $key : null,
        ])->save();

        return $source;
    }
}
