<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Support\SecurityMessageSources;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Switches open and click recording on or off for one message source. Off is the default for every
 * source. Sign-in and security mail refuses to be switched on, whoever asks.
 *
 * @method static OutboundMessageSource run(OutboundMessageSource $source, bool $enabled)
 */
final class SetOutboundMessageSourceEngagementAction
{
    use AsFake;
    use AsObject;

    public function handle(OutboundMessageSource $source, bool $enabled): OutboundMessageSource
    {
        throw_if($enabled && SecurityMessageSources::isSecurity($source->source_class), RuntimeException::class, 'Opens and clicks are never recorded for sign-in or security mail.');

        $source->forceFill(['track_engagement' => $enabled])->save();

        return $source;
    }
}
