<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Data\OutboundMessageSourceHealthData;
use Capell\MailLog\Enums\OutboundMessageHealthMetric;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\OutboundMessageBreaker;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Support\Health\OutboundMessageHealthThresholds;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Judges every message source against its limits and keeps one open incident per source and metric.
 *
 * A source that crosses a limit opens an incident and administrators are told once. While the
 * incident stays open nothing more is sent, however many messages follow. When the source is back
 * inside its limits the incident closes and administrators get one recovery notice.
 *
 * The open incidents live on the source row, so the next run knows what has already been announced.
 * The incident is saved before the notice goes out, so a failing notice is never repeated every hour.
 *
 * @method static array{opened: int, resolved: int} run(?CarbonImmutable $now = null)
 */
final class EvaluateOutboundMessageHealthAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array{opened: int, resolved: int} the incidents opened and closed by this run
     */
    public function handle(?CarbonImmutable $now = null): array
    {
        $totals = ['opened' => 0, 'resolved' => 0];

        if (! Config::boolean('mail-log.health.enabled', true)) {
            return $totals;
        }

        $now ??= CarbonImmutable::now();
        $window = max(1, Config::integer('mail-log.health.window_hours', 24));
        $health = BuildOutboundMessageHealthAction::run($now->subHours($window), $now);
        $held = OutboundMessageBreaker::query()->pluck('scope_key')->all();

        OutboundMessageSource::query()->eachById(function (OutboundMessageSource $source) use ($health, $held, $now, $window, &$totals): void {
            $result = $this->evaluate($source, $health[$source->source_key] ?? OutboundMessageSourceHealthData::empty($source->source_key), in_array($source->source_key, $held, true) || in_array('*', $held, true), $now, $window);

            $totals['opened'] += $result['opened'];
            $totals['resolved'] += $result['resolved'];
        });

        return $totals;
    }

    /**
     * @return array{opened: int, resolved: int}
     */
    private function evaluate(OutboundMessageSource $source, OutboundMessageSourceHealthData $health, bool $held, CarbonImmutable $now, int $window): array
    {
        $thresholds = OutboundMessageHealthThresholds::for($source);
        $minSample = max(1, Config::integer('mail-log.health.min_sample', 20));
        $open = $source->health_incidents ?? [];
        $breaches = [];
        $settled = [];

        foreach ([
            [OutboundMessageHealthMetric::Bounce, $health->bounceRate(), $health->sent],
            [OutboundMessageHealthMetric::Complaint, $health->complaintRate(), $health->sent],
            [OutboundMessageHealthMetric::Failure, $health->failureRate(), $health->attempts()],
        ] as [$metric, $rate, $sample]) {
            $limit = $thresholds->limit($metric);

            if ($sample >= $minSample && $rate > $limit) {
                $breaches[$metric->value] = ['value' => $rate, 'limit' => $limit];
            } elseif ($sample >= $minSample || $this->hasAgedOut($open[$metric->value] ?? null, $now, $window)) {
                // Enough messages to judge, inside the limit, or the bad period has left the window.
                $settled[$metric->value] = true;
            }
        }

        $silence = $this->silence($source, $thresholds, $held, $now);

        if ($silence === 'silent') {
            $breaches[OutboundMessageHealthMetric::Silence->value] = ['value' => (float) $this->hoursSince($source, $now), 'limit' => $thresholds->limit(OutboundMessageHealthMetric::Silence)];
        } else {
            $settled[OutboundMessageHealthMetric::Silence->value] = $silence;
        }

        $opened = [];
        $resolved = [];

        foreach ($breaches as $metric => $breach) {
            if (! array_key_exists($metric, $open)) {
                $opened[$metric] = $breach;
                $open[$metric] = ['opened_at' => $now->toIso8601String(), ...$breach];
            }
        }

        foreach ($settled as $metric => $how) {
            if (array_key_exists($metric, $open) && ! array_key_exists($metric, $breaches)) {
                // `true` is a real recovery; `'expired'` means a silent source stopped being one that normally sends.
                if ($how === true) {
                    $resolved[$metric] = $open[$metric];
                }

                unset($open[$metric]);
            }
        }

        if ($opened === [] && $resolved === [] && ($source->health_incidents ?? []) === $open) {
            return ['opened' => 0, 'resolved' => 0];
        }

        $source->forceFill(['health_incidents' => $open === [] ? null : $open])->save();

        if ($opened !== []) {
            NotifyAdminsOfSourceHealthAction::run($source, $opened, false);
        }

        if ($resolved !== []) {
            NotifyAdminsOfSourceHealthAction::run($source, $resolved, true);
        }

        return ['opened' => count($opened), 'resolved' => count($resolved)];
    }

    /**
     * 'silent' when a source that normally sends has stopped, true when it is sending, false when it
     * is not being watched (never sent, held by the breaker, switched off), and 'expired' when it has
     * been quiet so long that it no longer counts as a source that normally sends.
     */
    private function silence(OutboundMessageSource $source, OutboundMessageHealthThresholds $thresholds, bool $held, CarbonImmutable $now): string|bool
    {
        if (! $thresholds->watchesSilence() || $held) {
            return false;
        }

        $lastSent = $source->last_sent_at;

        if (! $lastSent instanceof CarbonImmutable) {
            return false;
        }

        $cutoff = $now->subMinutes((int) round($thresholds->limit(OutboundMessageHealthMetric::Silence) * 60));

        if ($lastSent >= $cutoff) {
            return true;
        }

        $days = max(1, Config::integer('mail-log.health.silence_lookback_days', 7));
        $sent = MailLogEntry::query()
            ->where('source_key', $source->source_key)
            ->whereNotNull('sent_at')
            ->where('created_at', '>=', $cutoff->subDays($days))
            ->where('created_at', '<', $cutoff)
            ->count();

        return $sent / $days >= (is_numeric($minimum = Config::get('mail-log.health.silence_min_daily_average', 5)) ? (float) $minimum : 5.0) ? 'silent' : 'expired';
    }

    private function hoursSince(OutboundMessageSource $source, CarbonImmutable $now): int
    {
        return $source->last_sent_at instanceof CarbonImmutable ? (int) $source->last_sent_at->diffInHours($now, true) : 0;
    }

    /** @param  array<string, mixed>|null  $incident */
    private function hasAgedOut(?array $incident, CarbonImmutable $now, int $window): bool
    {
        $openedAt = is_array($incident) && is_string($incident['opened_at'] ?? null) ? CarbonImmutable::parse($incident['opened_at']) : null;

        return $openedAt instanceof CarbonImmutable && $openedAt <= $now->subHours($window);
    }
}
