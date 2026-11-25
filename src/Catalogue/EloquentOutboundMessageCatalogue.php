<?php

declare(strict_types=1);

namespace Capell\MailLog\Catalogue;

use Capell\Core\Contracts\Messaging\OutboundMessageCatalogue;
use Capell\Core\Data\Messaging\OutboundMessageCatalogueEntryData;
use Capell\Core\Data\Messaging\OutboundMessageSourceData;
use Capell\Core\Enums\Messaging\OutboundMessageKind;
use Capell\MailLog\Models\OutboundMessageSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Override;

/**
 * Keeps the catalogue in the `outbound_message_sources` table. Rows are keyed by source key, so a
 * second write for the same source is a no-op, including one that loses a race to the unique index.
 */
final class EloquentOutboundMessageCatalogue implements OutboundMessageCatalogue
{
    private const int CLASS_LENGTH = 255;

    #[Override]
    public function discover(OutboundMessageSourceData $source): bool
    {
        if ($this->find($source) instanceof OutboundMessageSource) {
            return false;
        }

        // A notification whose channel is still unknown is already known once any of its channels is.
        if ($source->channel === null && $this->sameClass($source)->exists()) {
            return false;
        }

        return $this->create($source, discoveredStatically: true) instanceof OutboundMessageSource;
    }

    #[Override]
    public function observe(OutboundMessageSourceData $source): bool
    {
        if ($this->find($source) instanceof OutboundMessageSource) {
            return false;
        }

        // The first send of a notification found before it was sent names the channel it was
        // waiting for, so the row it was listed under takes the channel instead of a new source.
        if ($source->channel !== null && $source->kind === OutboundMessageKind::Notification) {
            $listed = $this->sameClass($source)->whereNull('channel')->first();

            if ($listed instanceof OutboundMessageSource) {
                $listed->forceFill(['channel' => $source->channel, 'source_key' => $source->key()])->save();

                return false;
            }
        }

        return $this->create($source, discoveredStatically: false) instanceof OutboundMessageSource;
    }

    #[Override]
    public function markSent(OutboundMessageSourceData $source): void
    {
        $this->observe($source);

        OutboundMessageSource::query()
            ->where('source_key', $source->key())
            ->update([
                'send_count' => OutboundMessageSource::query()->getQuery()->raw('send_count + 1'),
                'last_sent_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /** @return list<OutboundMessageCatalogueEntryData> */
    #[Override]
    public function entries(): array
    {
        return array_values(OutboundMessageSource::query()
            ->orderBy('source_key')
            ->get()
            ->map(static fn (OutboundMessageSource $source): OutboundMessageCatalogueEntryData => $source->toEntryData())
            ->all());
    }

    public function find(OutboundMessageSourceData $source): ?OutboundMessageSource
    {
        return OutboundMessageSource::query()->where('source_key', $source->key())->first();
    }

    /** @return Builder<OutboundMessageSource> */
    private function sameClass(OutboundMessageSourceData $source): Builder
    {
        return OutboundMessageSource::query()
            ->where('kind', $source->kind->value)
            ->where('source_class', $source->sourceClass);
    }

    private function create(OutboundMessageSourceData $source, bool $discoveredStatically): ?OutboundMessageSource
    {
        try {
            return OutboundMessageSource::query()->create([
                'source_key' => mb_substr($source->key(), 0, 191),
                'kind' => $source->kind,
                'source_class' => $source->sourceClass === null ? null : mb_substr($source->sourceClass, 0, self::CLASS_LENGTH),
                'channel' => $source->channel === null ? null : mb_substr($source->channel, 0, 191),
                'owning_package' => $source->owningPackage,
                'discovered_statically' => $discoveredStatically,
                'first_seen_at' => now(),
                'reviewed_at' => FrameworkMessageSources::includes($source->sourceClass) ? now() : null,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }
}
