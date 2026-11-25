<?php

declare(strict_types=1);

namespace Capell\MailLog\Support\Health;

use Capell\MailLog\Enums\OutboundMessageHealthMetric;
use Capell\MailLog\Models\OutboundMessageSource;
use Illuminate\Support\Facades\Config;

/**
 * The limits one source is judged against: what an administrator set for it, otherwise the configured
 * defaults. A limit that is not a sensible number is ignored, so a bad value never silences monitoring.
 */
final readonly class OutboundMessageHealthThresholds
{
    /**
     * @param  array<string, float>  $values
     */
    private function __construct(private array $values) {}

    public static function for(OutboundMessageSource $source): self
    {
        $values = [];
        $overrides = $source->health_thresholds;

        foreach (OutboundMessageHealthMetric::cases() as $metric) {
            $override = is_array($overrides) ? ($overrides[$metric->value] ?? null) : null;

            $values[$metric->value] = is_numeric($override) && (float) $override >= 0
                ? (float) $override
                : self::default($metric);
        }

        return new self($values);
    }

    public static function default(OutboundMessageHealthMetric $metric): float
    {
        $key = match ($metric) {
            OutboundMessageHealthMetric::Silence => 'silence_after_hours',
            default => $metric->value,
        };

        $value = Config::get('mail-log.health.' . $key);

        return is_numeric($value) ? (float) $value : 0.0;
    }

    public function limit(OutboundMessageHealthMetric $metric): float
    {
        return $this->values[$metric->value];
    }

    /** Silence is only watched while its hours are above zero. */
    public function watchesSilence(): bool
    {
        return $this->limit(OutboundMessageHealthMetric::Silence) > 0;
    }
}
