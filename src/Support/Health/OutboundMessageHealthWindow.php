<?php

declare(strict_types=1);

namespace Capell\MailLog\Support\Health;

use Capell\MailLog\Actions\BuildOutboundMessageHealthAction;
use Capell\MailLog\Data\OutboundMessageSourceHealthData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * The counts for the health window ending now, worked out once per request however many catalogue
 * rows ask, so the admin table runs two grouped queries rather than two per row.
 */
final class OutboundMessageHealthWindow
{
    /** @var array<string, OutboundMessageSourceHealthData>|null */
    private ?array $health = null;

    public function for(string $sourceKey): OutboundMessageSourceHealthData
    {
        $this->health ??= BuildOutboundMessageHealthAction::run(
            CarbonImmutable::now()->subHours(max(1, Config::integer('mail-log.health.window_hours', 24))),
            CarbonImmutable::now(),
        );

        return $this->health[$sourceKey] ?? OutboundMessageSourceHealthData::empty($sourceKey);
    }
}
