<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Enums\OutboundMessageHealthMetric;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Support\Health\OutboundMessageHealthThresholds;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Saves the alert limits for one message source. A limit equal to the configured default is not stored,
 * so a later change to the default still reaches the source. Rates are percentages from 0 to 100 and
 * silence is hours; a silence of 0 stops the source being watched for silence.
 *
 * @method static OutboundMessageSource run(OutboundMessageSource $source, array<string, mixed> $limits)
 */
final class SetOutboundMessageSourceHealthThresholdsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, mixed>  $limits  metric value => limit
     */
    public function handle(OutboundMessageSource $source, array $limits): OutboundMessageSource
    {
        $overrides = [];

        foreach (OutboundMessageHealthMetric::cases() as $metric) {
            if (! array_key_exists($metric->value, $limits)) {
                continue;
            }

            $limit = $limits[$metric->value];
            $max = $metric->isRate() ? 100.0 : 8760.0;

            throw_unless(is_numeric($limit) && (float) $limit >= 0 && (float) $limit <= $max, InvalidArgumentException::class, 'The limit for ' . $metric->value . ' must be between 0 and ' . $max . '.');

            if (abs((float) $limit - OutboundMessageHealthThresholds::default($metric)) > 0.00001) {
                $overrides[$metric->value] = (float) $limit;
            }
        }

        $source->forceFill(['health_thresholds' => $overrides === [] ? null : $overrides])->save();

        return $source;
    }
}
