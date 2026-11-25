<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Data\OutboundMessageSourceHealthData;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\OutboundHeldMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Counts, for every message source that sent anything in a period, how many messages were sent,
 * failed, bounced, drew a spam complaint, fell back to the second mailer and were held by the
 * circuit breaker. The counts come straight from the Mail Log entries and held messages, in one
 * grouped query each, so nothing is stored a second time.
 *
 * @method static array<string, OutboundMessageSourceHealthData> run(CarbonImmutable $from, CarbonImmutable $to)
 */
final class BuildOutboundMessageHealthAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array<string, OutboundMessageSourceHealthData> keyed by source key
     */
    public function handle(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $health = [];

        $rows = MailLogEntry::query()
            ->toBase()
            ->whereNotNull('source_key')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->groupBy('source_key')
            ->select('source_key')
            ->selectRaw('COUNT(sent_at) AS sent')
            ->selectRaw('COUNT(failed_at) AS failed')
            ->selectRaw('COUNT(bounced_at) AS bounced')
            ->selectRaw('COUNT(complained_at) AS complained')
            ->selectRaw('COUNT(fallback_from) AS fell_back')
            ->get();

        foreach ($rows as $row) {
            $key = (string) $row->source_key;
            $health[$key] = new OutboundMessageSourceHealthData(
                $key,
                (int) $row->sent,
                (int) $row->failed,
                (int) $row->bounced,
                (int) $row->complained,
                (int) $row->fell_back,
                0,
            );
        }

        $held = OutboundHeldMessage::query()
            ->toBase()
            ->where('held_at', '>=', $from)
            ->where('held_at', '<', $to)
            ->groupBy('source_key')
            ->select('source_key', DB::raw('COUNT(*) AS held'))
            ->get();

        foreach ($held as $row) {
            $key = (string) $row->source_key;
            $current = $health[$key] ?? OutboundMessageSourceHealthData::empty($key);
            $health[$key] = new OutboundMessageSourceHealthData(
                $key,
                $current->sent,
                $current->failed,
                $current->bounced,
                $current->complained,
                $current->fellBack,
                (int) $row->held,
            );
        }

        return $health;
    }
}
