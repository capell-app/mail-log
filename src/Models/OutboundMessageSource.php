<?php

declare(strict_types=1);

namespace Capell\MailLog\Models;

use Capell\Core\Data\Messaging\OutboundMessageCatalogueEntryData;
use Capell\Core\Data\Messaging\OutboundMessageSourceData;
use Capell\Core\Enums\Messaging\OutboundMessageKind;
use Capell\Core\Support\TableName;
use Capell\MailLog\Support\SecurityMessageSources;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Config;
use Override;

/**
 * One kind of message the site can send, on one channel. Holds no message content and nothing
 * about who received it.
 *
 * @property int $id
 * @property string $source_key
 * @property OutboundMessageKind $kind
 * @property string|null $source_class
 * @property string|null $channel
 * @property string|null $owning_package
 * @property bool $discovered_statically
 * @property int $send_count
 * @property bool $track_engagement
 * @property CarbonImmutable $first_seen_at
 * @property CarbonImmutable|null $last_sent_at
 * @property array<string, float|int|string|null>|null $health_thresholds
 * @property array<string, array{opened_at: string, value: float, limit: float}>|null $health_incidents
 * @property CarbonImmutable|null $reviewed_at
 * @property int|null $reviewed_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
final class OutboundMessageSource extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $guarded = ['id'];

    #[Override]
    public function getTable(): string
    {
        return TableName::resolve(Config::string('mail-log.sources_table_name', 'outbound_message_sources'));
    }

    /**
     * Opens and clicks are recorded only for a source an administrator switched on, and never for
     * sign-in or security mail, whatever the switch says.
     */
    public function recordsEngagement(): bool
    {
        return $this->track_engagement && ! SecurityMessageSources::isSecurity($this->source_class);
    }

    public function isNew(): bool
    {
        return ! $this->reviewed_at instanceof CarbonImmutable;
    }

    /** The usual hourly rate the circuit breaker measures spikes against; zero until it is learnt. */
    public function hourlyBaseline(): float
    {
        $value = $this->getAttribute('hourly_baseline');

        return is_numeric($value) ? (float) $value : 0.0;
    }

    public function toSourceData(): OutboundMessageSourceData
    {
        return new OutboundMessageSourceData($this->kind, $this->source_class, $this->channel, $this->owning_package);
    }

    public function toEntryData(): OutboundMessageCatalogueEntryData
    {
        return new OutboundMessageCatalogueEntryData(
            source: $this->toSourceData(),
            firstSeenAt: $this->first_seen_at,
            lastSentAt: $this->last_sent_at,
            sendCount: $this->send_count,
            discoveredStatically: $this->discovered_statically,
            reviewedAt: $this->reviewed_at,
        );
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'kind' => OutboundMessageKind::class,
            'discovered_statically' => 'boolean',
            'send_count' => 'integer',
            'track_engagement' => 'boolean',
            'health_thresholds' => 'array',
            'health_incidents' => 'array',
            'reviewed_by' => 'integer',
            'first_seen_at' => 'immutable_datetime',
            'last_sent_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
