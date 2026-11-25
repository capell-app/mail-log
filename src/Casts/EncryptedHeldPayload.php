<?php

declare(strict_types=1);

namespace Capell\MailLog\Casts;

use Capell\MailLog\Support\Breaker\HeldOutboundMessagePayload;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Override;
use UnexpectedValueException;

/**
 * A held message's payload, encrypted at rest. The framework serialises and restores the object
 * with the application key's authenticated encryption, so the package never calls unserialize().
 * The stored value has the format earlier releases wrote, so existing held rows release unchanged.
 * A value that cannot be decrypted or is not a held payload throws rather than reading as empty.
 *
 * @implements CastsAttributes<HeldOutboundMessagePayload|null, HeldOutboundMessagePayload|null>
 */
final class EncryptedHeldPayload implements CastsAttributes
{
    #[Override]
    public function get(Model $model, string $key, mixed $value, array $attributes): ?HeldOutboundMessagePayload
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new UnexpectedValueException('The held message could not be restored.');
        }

        $payload = Crypt::decrypt($value);

        if (! $payload instanceof HeldOutboundMessagePayload) {
            throw new UnexpectedValueException('The held message could not be restored.');
        }

        return $payload;
    }

    #[Override]
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! $value instanceof HeldOutboundMessagePayload) {
            throw new UnexpectedValueException('Only a held message payload can be stored.');
        }

        return Crypt::encrypt($value);
    }
}
