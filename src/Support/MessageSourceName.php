<?php

declare(strict_types=1);

namespace Capell\MailLog\Support;

use Capell\Core\Data\Messaging\OutboundMessageSourceData;

/** Turns the key a source is stored under (`kind|class|channel`) into the name the message catalogue shows for it. */
final class MessageSourceName
{
    public static function fromKey(string $key): string
    {
        [, $class, $channel] = array_pad(explode('|', $key, 3), 3, '');

        if ($class === '') {
            return $key;
        }

        $name = $class === '-' ? (string) __('capell-mail-log::package.catalogue.unattributed') : class_basename($class);

        return $channel === '' || $channel === OutboundMessageSourceData::UNKNOWN_CHANNEL
            ? $name
            : (string) __('capell-mail-log::package.breaker.source_on_channel', ['source' => $name, 'channel' => class_basename($channel)]);
    }
}
