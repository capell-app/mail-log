<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\Core\Actions\Messaging\ResolveOutboundMessageOwnerAction;
use Capell\Core\Data\Messaging\OutboundMessageSourceData;
use Capell\Core\Enums\Messaging\OutboundMessageKind;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Turns what Laravel reports about a send into its catalogue source. Mail data carries Laravel's
 * own `__laravel_notification` and `__laravel_mailable` names; mail with neither came from a raw
 * `Mail::raw()` or `Mail::send()` call and is the unattributed mail source.
 *
 * @method static OutboundMessageSourceData run(array<array-key, mixed> $mailData)
 */
final class ResolveOutboundMessageSourceAction
{
    use AsFake;
    use AsObject;

    public static function forNotification(string $class, string $channel): OutboundMessageSourceData
    {
        return new OutboundMessageSourceData(OutboundMessageKind::Notification, $class, $channel, ResolveOutboundMessageOwnerAction::run($class));
    }

    /**
     * @param  array<array-key, mixed>  $mailData
     */
    public function handle(array $mailData): OutboundMessageSourceData
    {
        $notification = $this->className($mailData['__laravel_notification'] ?? null);

        if ($notification !== null) {
            return self::forNotification($notification, 'mail');
        }

        $mailable = $this->className($mailData['__laravel_mailable'] ?? null);

        if ($mailable !== null) {
            return new OutboundMessageSourceData(OutboundMessageKind::Mailable, $mailable, 'mail', ResolveOutboundMessageOwnerAction::run($mailable));
        }

        return OutboundMessageSourceData::unattributed('mail');
    }

    private function className(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? ltrim(trim($value), '\\') : null;
    }
}
