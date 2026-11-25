<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Data\MailHealthDigestData;
use Capell\MailLog\Data\OutboundMessageSourceHealthData;
use Capell\MailLog\Enums\OutboundMessageHealthMetric;
use Capell\MailLog\Models\OutboundMessageSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Builds the mail health section of the operations digest for one day: the day's totals, the
 * sources with the most failures, bounces and complaints, and every alert still open.
 *
 * @method static MailHealthDigestData run(CarbonImmutable $date, int $limit = 5)
 */
final class BuildMailHealthDigestAction
{
    use AsFake;
    use AsObject;

    public function handle(CarbonImmutable $date, int $limit = 5): MailHealthDigestData
    {
        $start = $date->setTimezone(Config::string('app.timezone', 'UTC'))->startOfDay();
        $health = BuildOutboundMessageHealthAction::run($start, $start->addDay());
        $sources = OutboundMessageSource::query()->whereIn('source_key', array_keys($health))->get()->keyBy('source_key');

        $ranked = array_values($health);
        usort($ranked, static fn (OutboundMessageSourceHealthData $a, OutboundMessageSourceHealthData $b): int => [$b->failed + $b->bounced + $b->complained + $b->held, $b->sent] <=> [$a->failed + $a->bounced + $a->complained + $a->held, $a->sent]);

        $rows = [];

        foreach (array_slice($ranked, 0, max(1, $limit)) as $item) {
            $source = $sources->get($item->sourceKey);
            $rows[] = [
                'source' => $source instanceof OutboundMessageSource ? $this->name($source) : $item->sourceKey,
                'channel' => $source instanceof OutboundMessageSource ? (string) ($source->channel ?? '') : '',
                'sent' => $item->sent,
                'failed' => $item->failed,
                'bounced' => $item->bounced,
                'complained' => $item->complained,
                'fell_back' => $item->fellBack,
                'held' => $item->held,
                'bounce_rate' => $item->bounceRate(),
                'complaint_rate' => $item->complaintRate(),
                'failure_rate' => $item->failureRate(),
            ];
        }

        $incidents = [];

        OutboundMessageSource::query()->whereNotNull('health_incidents')->eachById(function (OutboundMessageSource $source) use (&$incidents): void {
            $metrics = [];

            foreach (array_keys($source->health_incidents ?? []) as $metric) {
                $metric = OutboundMessageHealthMetric::tryFrom((string) $metric);

                if ($metric instanceof OutboundMessageHealthMetric) {
                    $metrics[] = $metric->label();
                }
            }

            if ($metrics !== []) {
                $incidents[] = ['source' => $this->name($source), 'metrics' => $metrics];
            }
        });

        return new MailHealthDigestData(
            date: $start->toDateString(),
            sent: array_sum(array_map(static fn (OutboundMessageSourceHealthData $h): int => $h->sent, $health)),
            failed: array_sum(array_map(static fn (OutboundMessageSourceHealthData $h): int => $h->failed, $health)),
            bounced: array_sum(array_map(static fn (OutboundMessageSourceHealthData $h): int => $h->bounced, $health)),
            complained: array_sum(array_map(static fn (OutboundMessageSourceHealthData $h): int => $h->complained, $health)),
            fellBack: array_sum(array_map(static fn (OutboundMessageSourceHealthData $h): int => $h->fellBack, $health)),
            held: array_sum(array_map(static fn (OutboundMessageSourceHealthData $h): int => $h->held, $health)),
            sources: $rows,
            openIncidents: $incidents,
        );
    }

    private function name(OutboundMessageSource $source): string
    {
        return $source->source_class === null ? (string) __('capell-mail-log::package.catalogue.unattributed') : class_basename($source->source_class);
    }
}
