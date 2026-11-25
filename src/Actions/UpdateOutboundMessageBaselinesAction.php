<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Models\OutboundMessageBreaker;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Support\Breaker\OutboundMessageRateCounter;
use Carbon\CarbonImmutable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Learns each source's usual hourly rate from the hour that just ended, as a decaying average, so a
 * spike is measured against what the source normally sends. A held source does not learn, so an
 * attack cannot raise its own limit.
 *
 * @method static int run(?CarbonImmutable $at = null)
 */
final class UpdateOutboundMessageBaselinesAction
{
    use AsFake;
    use AsObject;

    private const float WEIGHT = 0.2;

    public function __construct(
        private readonly OutboundMessageRateCounter $counter,
    ) {}

    public function handle(?CarbonImmutable $at = null): int
    {
        $at ??= CarbonImmutable::now();
        $held = OutboundMessageBreaker::query()->pluck('scope_key')->all();
        $updated = 0;

        OutboundMessageSource::query()
            ->whereNotIn('source_key', $held)
            ->where('first_seen_at', '<=', $at->subHour())
            ->eachById(function (OutboundMessageSource $source) use ($at, &$updated): void {
                $count = $this->counter->previousHour($source->source_key, $at);
                $baseline = $source->hourlyBaseline();
                $next = $baseline <= 0 ? (float) $count : $baseline * (1 - self::WEIGHT) + $count * self::WEIGHT;

                $source->forceFill(['hourly_baseline' => round($next, 2)])->save();
                $updated++;
            });

        return $updated;
    }
}
