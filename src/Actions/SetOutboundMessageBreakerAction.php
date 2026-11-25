<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Enums\OutboundMessageHoldReason;
use Capell\MailLog\Models\OutboundMessageBreaker;
use Capell\MailLog\Support\Breaker\OutboundMessageRateCounter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * An administrator's switch: pause every outbound message except sign-in and security mail (scope
 * `*`), or resume it; or resume one held source. Messages already held stay held until released or
 * discarded.
 *
 * @method static void run(string $scope, bool $tripped, ?Authenticatable $user = null)
 */
final class SetOutboundMessageBreakerAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly OutboundMessageRateCounter $counter,
    ) {}

    public function handle(string $scope, bool $tripped, ?Authenticatable $user = null): void
    {
        if (! $tripped) {
            OutboundMessageBreaker::query()->where('scope_key', $scope)->delete();
            // Otherwise the next message would trip it again on the count that tripped it.
            $this->counter->reset($scope);

            return;
        }

        OutboundMessageBreaker::query()->firstOrCreate(['scope_key' => $scope], [
            'reason' => OutboundMessageHoldReason::Paused,
            'tripped_by' => $user?->getAuthIdentifier(),
            'tripped_at' => CarbonImmutable::now(),
        ]);
    }
}
